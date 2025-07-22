<?php

namespace gipht;

const OBJ_COMMIT = 1;
const OBJ_TREE = 2;
const OBJ_BLOB = 3;
const OBJ_TAG = 4;
const OBJ_OFS_DELTA = 6;
const OBJ_REF_DELTA = 7;

const OBJ_TYPE_NAME = [
    OBJ_COMMIT      => 'commit',
    OBJ_TREE        => 'tree',
    OBJ_BLOB        => 'blob',
    OBJ_TAG         => 'tag',
    OBJ_OFS_DELTA   => 'ofs_delta',
    OBJ_REF_DELTA   => 'ref_delta',
];

function git_dir() {
    static $git_dir;
    if ($git_dir === null) {
        $git_dir = getenv('GIT_DIR') ? getenv('GIT_DIR') : '.git';
    }
    return $git_dir;
}

function git_dir_path($path) {
    return git_dir() . '/' . $path;
}

// TODO: stream content, maybe use stream wrapper
function git_read_object($sha) {
    [$found, $type, $length, $body] = git_read_object_data($sha);

    if (!$found) {
        [$found, $type, $length, $body] = git_read_object_data_from_pack($sha);
    }

    if (!$found) {
        throw new \RuntimeException("object not found: $sha");
    }

    if ($type === 'commit') {
        [$headers_raw, $message] = explode("\n\n", $body, 2);

        $headers = [];
        foreach (explode("\n", $headers_raw) as $line) {
            [$key, $val] = explode(' ', $line, 2);
            $headers[$key] = $val;
        }

        return [
            'type' => $type,
            'length' => $length,
            'headers' => $headers,
            'message' => $message,
            // 'title' => explode("\n", $message, 2)[0],
        ];
    }

    if ($type === 'tree') {
        $entries = [];

        while ($body) {
            $stat = substr($body, 0, strpos($body, "\0"));
            $body = substr($body, strlen($stat)+1);

            [$mode, $name] = explode(' ', $stat);

            $entry_sha = bin2hex(substr($body, 0, 40));
            $body = substr($body, 40);

            $entries[] = ['mode' => $mode, 'name' => $name, 'sha' => $entry_sha];
        }

        return [
            'type' => $type,
            'length' => $length,
            'entries' => $entries,
        ];
    }

    if ($type === 'blob') {
        return [
            'type' => $type,
            'length' => $length,
            'body' => $body,
        ];
    }

    throw new \RuntimeException(sprintf('unknown object type %s', $type));
}

function git_read_object_data($sha) {
    $path = git_dir_path(sprintf('objects/%s/%s', substr($sha, 0, 2), substr($sha, 2)));

    if (!file_exists($path)) {
        return [false, null, null, null];
    }

    $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
    $body = inflate_add($inflate, file_get_contents($path));

    $header = substr($body, 0, strpos($body, "\0"));
    $body = substr($body, strlen($header)+1);

    [$type, $length] = explode(' ', $header);

    return [true, $type, $length, $body];
}

// https://git-scm.com/docs/pack-format
// https://github.com/git/git/blob/master/Documentation/gitrepository-layout.adoc
// https://medium.com/@concertdaw/sneaky-git-number-encoding-ddcc5db5329f
// https://codewords.recurse.com/images/three/varint.svg
// https://github.com/git/git/blob/v2.17.0/packfile.c#L908-L931
// https://shafiul.github.io/gitbook/7_the_packfile.html
// https://dev.to/calebsander/git-internals-part-2-packfiles-1jg8
// https://git-scm.com/docs/git-verify-pack
// ➜  ~ echo 9f08 | xxd -r -p | xxd -b
// ➜  ~ bitwise 0x9f08
function git_read_object_offset_from_pack_idx($sha) {
    foreach (glob(git_dir_path('objects/pack/*.idx')) as $packfile_idx) {
        $file = fopen($packfile_idx, 'r');
        $magic = fread($file, 4);
        if ("\377tOc" !== $magic) {
            throw new \RuntimeException("invalid packfile header for $packfile");
        }
        $version = unpack('N', fread($file, 4))[1];
        if (2 !== $version) {
            throw new \RuntimeException("invalid packfile version for $packfile");
        }

        // first-level fan-out table
        $fan_out_table = [];
        for ($i = 0; $i < 256; $i++) {
            $fan_out_table[] = unpack('N', fread($file, 4))[1];
        }

        // TODO: seek and index directly into hex2bin($sha[0]) instead of looping over all 256 entries.
        $found = null;

        // A table of sorted object names. These are packed together without offset values to reduce the cache footprint of the binary search for a specific object name.
        $previous_objects = 0;
        for ($i = 0; $i < 256; $i++) {
            $objects = $fan_out_table[$i];
            for ($j = 0; $j < ($objects - $previous_objects); $j++) {
                $hash = bin2hex(fread($file, 20));
                if ($hash === $sha) {
                    $found = $objects-1;
                    break;
                }
            }
            $previous_objects = $objects;
        }
        // $total_objects = $objects;
        $total_objects = $fan_out_table[255];

        // your hash is in another packfile
        if ($found === null) {
            continue;
        }

        // A table of 4-byte CRC32 values of the packed object data. This is new in v2 so compressed data can be copied directly from pack to pack during repacking without undetected data corruption.
        fseek($file, 4*$total_objects, SEEK_CUR);

        // A table of 4-byte offset values (in network byte order). These are usually 31-bit pack file offsets, but large offsets are encoded as an index into the next table with the msbit set.
        // TODO: seek directly to 4*obj
        $offset_64_bit = false;
        for ($i = 0; $i < $total_objects; $i++) {
            $offset = unpack('N', fread($file, 4))[1];
            if ($i === $found) {
                if ($offset & (1<<31)) {
                    $offset_64_bit = $offset & ~(1<<31);
                    continue;
                }
                return [true, basename($packfile_idx, '.idx'), $offset];
            }
        }

        if ($offset_64_bit) {
            // A table of 8-byte offset entries (empty for pack files less than 2 GiB). Pack files are organized with heavily used objects toward the front, so most object references should not need to refer to this table.
            seek($file, $offset_64_bit * 8, SEEK_CUR);
            $offset = unpack('J', fread($file, 8))[1];
            return [true, basename($packfile_idx, '.idx'), $offset];
        }

        // The same trailer as a v1 pack file:
        // - A copy of the pack checksum at the end of corresponding packfile.
        // - Index checksum of all of the above.
    }

    return [false, null, null];
}

function git_read_object_data_from_pack($sha) {
    [$found, $basename, $offset] = git_read_object_offset_from_pack_idx($sha);

    if (!$found) {
        return [false, null, null, null];
    }

    $packfile = git_dir_path("objects/pack/$basename.pack");
    $file = fopen($packfile, 'r');

    [$type, $length, $body] = git_read_pack_object($file, $offset);

    return [true, $type, $length, $body];
}

function apply_delta($file, $base_object_body) {
    $result = '';

    while ($b < strlen($buf)-1) {
        $instruction = unpack('C', $buf[$b++])[1];

        if (($instruction & 0x80) == 0) {
            // data
            $data_bytes = $instruction & 0x7f;
            for ($i = 0; $i < $data_bytes; $i++) {
                // if encoding causes issues here we can unpack and then re-pack at the end
                $result .= $buf[$b++];
            }
        } else {
            // copy
            $present_bytes = $instruction & 0x7f;

            $value = 0;
            for ($i = 0; $i < 4; $i++) {
                if (($present_bytes & 0x01) != 0) {
                    $byte = unpack('C', $buf[$b++])[1];
                    $value |= $byte << ($i * 8);
                }
                $present_bytes >>= 1;
            }
            $copy_offset = $value;

            $value = 0;
            for ($i = 0; $i < 3; $i++) {
                if (($present_bytes & 0x01) != 0) {
                    $byte = unpack('C', $buf[$b++])[1];
                    $value |= $byte << ($i * 8);
                }
                $present_bytes >>= 1;
            }
            $copy_size = $value;

            if ($copy_size === 0) {
                $copy_size = 0x10000;
            }

            $result .= substr($base_object_body, $copy_offset, $copy_size);
        }
    }

    return $result;
}

function git_read_pack_object($file, $offset) {
    fseek($file, $offset);

    $byte = unpack('C', fread($file, 1))[1];
    $type = OBJ_TYPE_NAME[($byte >> 4) & 7];

    $length = $byte & 15;
    $shift = 4;
    while ($byte & 0x80) {
        $byte = unpack('C', fread($file, 1))[1];
        $length |= ($byte & 0x7f) << $shift;
        $shift += 7;
    }

    if ($type === 'ofs_delta') {
        $delta_offset = 0;
        while (true) {
            $byte = unpack('C', fread($file, 1))[1];
            $delta_offset = ($delta_offset << 7) | ($byte & 0x7f);
            if (($byte & 0x80) == 0) {
                break;
            }
            $delta_offset++;
        }

        $base_offset = $offset - $delta_offset;

        // backup offset since we will seek to delta, then restore
        $current_offset = ftell($file);
        [$base_object_type, $base_object_lenth, $base_object_body] = git_read_pack_object($file, $base_offset);
        fseek($file, $current_offset);

        $buf = '';
        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        while (inflate_get_status($inflate) != ZLIB_STREAM_END) {
            $buf .= inflate_add($inflate, fread($file, 1));
        }
        $b = 0;

        $value = 0;
        $shift = 0;
        while (true) {
            $byte = unpack('C', $buf[$b++])[1];
            $value |= ($byte & 0x7f) << $shift;
            if (($byte & 0x80) == 0) {
                break;
            }
            $shift += 7;
        }
        $base_size = $value;

        $value = 0;
        $shift = 0;
        while (true) {
            $byte = unpack('C', $buf[$b++])[1];
            $value |= ($byte & 0x7f) << $shift;
            if (($byte & 0x80) == 0) {
                break;
            }
            $shift += 7;
        }
        $result_size = $value;

        $result = apply_delta($file, $base_object_body);

        return [$base_object_type, strlen($result), $result];
    }

    if ($type === 'ref_delta') {
        $ref = bin2hex(fread($file, 20));

        [$found, $base_object_type, $base_object_length, $base_object_body] = git_read_object_data($ref);
        if (!$found) {
            [$found, $type, $length, $body] = git_read_object_data_from_pack($ref);
        }
        if (!$found) {
            throw new \RuntimeException("object not found: $sha");
        }

        $result = apply_delta($file, $base_object_body);

        return [$base_object_type, strlen($result), $result];
    }

    $body = '';
    if ($length > 0) {
        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        while (inflate_get_status($inflate) != ZLIB_STREAM_END) {
            $body .= inflate_add($inflate, fread($file, 1));
        }
    }

    return [$type, $length, $body];
}

function reftable_varint_decode($buf, $b) {
    $byte = unpack('C', $buf[$b++])[1];
    $val = $byte & 0x7f;
    while ($byte & 0x80) {
        $byte = unpack('C', $buf[$b++])[1];
        $val = (($val + 1) << 7) | ($byte & 0x7f);
    }
    return [$val, $b];
}

const REFTABLE_HEADER_LENGTH = 24;
const REFTABLE_FOOTER_LENGTH = REFTABLE_HEADER_LENGTH + 8 + 8 + 8 + 8 + 8 + 4;

// reftable
// https://git-scm.com/docs/reftable
function reftable_get($ref) {
    $tables = explode("\n", trim(file_get_contents(git_dir_path('reftable/tables.list'))));
    foreach (array_reverse($tables) as $filename) {
        [$found, $hash] = reftable_get_from_file($filename, $ref);
        if ($found) {
            return [true, $hash];
        }
    }

    return [false, null];
}

function reftable_get_from_file($filename, $ref) {
    // reftable file format

    // first_block {
    //   header
    //   first_ref_block
    // }
    // ref_block*
    // ref_index*
    // obj_block*
    // obj_index*
    // log_block*
    // log_index*
    // footer

    $file = fopen(git_dir_path("reftable/$filename"), 'r');
    $stat = fstat($file);

    // 'REFT'
    // uint8( version_number = 1 )
    // uint24( block_size )
    // uint64( min_update_index )
    // uint64( max_update_index )

    $magic = fread($file, 4);
    if ('REFT' !== $magic) {
        throw new \RuntimeException("invalid reftable header for $filename");
    }
    $version = unpack('C', fread($file, 1))[1];
    if (1 !== $version) {
        // TODO: support version 2
        throw new \RuntimeException("invalid reftable version for $filename");
    }
    $block_size = unpack('N', "\0" . fread($file, 3))[1];
    $min_update_index = unpack('J', fread($file, 8))[1];
    $max_update_index = unpack('J', fread($file, 8))[1];

    $prev_block_len = null;
    $additional_block_offset = REFTABLE_HEADER_LENGTH;

    // loop over all blocks

    while (ftell($file) < ($stat['size'] - REFTABLE_FOOTER_LENGTH)) {
        // block
        $block_header = fread($file, 4);
        $block_type = $block_header[0];

        // check for padding from previous block
        if ($block_size > 0 && $prev_block_len && $block_type == "\x00") {
            fseek($file, $block_size-$block_len-4, SEEK_CUR);
            $block_header = fread($file, 4);
            $block_type = $block_header[0];
        }

        $block_len = unpack('N', $block_header)[1] & 0x0fff;

        // we just read 4 bytes, subtract those
        // block len includes 24 byte header for first block

        switch ($block_type) {
            case 'r':
                // ref block
                $block = fread($file, $block_len - 4 - $additional_block_offset);

                [$found, $hash] = reftable_scan_ref_block($block, $block_len, $additional_block_offset, $ref);
                if ($found) {
                    return [true, $hash];
                }

                break;
            case 'i':
                // index block (ref index, object index, log index)

                // 'i'
                // uint24( block_len )
                // index_record+
                // uint24( restart_offset )+
                // uint16( restart_count )
                // padding?

                // NOTE: we only care about ref blocks, so we just skip to the next reftable here.
                // uncomment this to ensure the rest of the reftable can be scanned successfully
                return;

                $block = fread($file, $block_len - 4 - $additional_block_offset);

                // skip for now
                break;
            case 'o':
                // object block

                // 'o'
                // uint24( block_len )
                // obj_record+
                // uint24( restart_offset )+
                // uint16( restart_count )
                // padding?

                $block = fread($file, $block_len - 4 - $additional_block_offset);

                // skip for now
                break;
            case 'g':
                // log block

                // 'g'
                // uint24( block_len )
                // zlib_deflate {
                //   log_record+
                //   uint24( restart_offset )+
                //   uint16( restart_count )
                // }

                // skip for now

                $buf = '';
                $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
                while (inflate_get_status($inflate) != ZLIB_STREAM_END) {
                    $buf .= inflate_add($inflate, fread($file, 1));
                }
                break;
            default:
                throw new \RuntimeException("invalid reftable block type $block_type in $filename");
        }

        $prev_block_len = $block_len;
        $additional_block_offset = 0;
    }

    return [false, null];
}

function reftable_scan_ref_block($block, $block_len, $additional_block_offset, $ref) {
    // uint24( block_len )
    // ref_record+
    // uint24( restart_offset )+
    // uint16( restart_count )
    // padding?

    $restart_count = unpack('n', substr($block, -2))[1];
    // skip over restart offsets
    $records_end = $block_len - $additional_block_offset - 2 - 4*$restart_count;

    // records

    // varint( prefix_length )
    // varint( (suffix_length << 3) | value_type )
    // suffix
    // varint( update_index_delta )
    // value?

    $prev = '';

    $b = 0;
    while ($b < $records_end) {
        [$prefix_length, $b] = reftable_varint_decode($block, $b);
        [$suffix_length_and_value_type, $b] = reftable_varint_decode($block, $b);
        $suffix_length = $suffix_length_and_value_type >> 3;
        $value_type = $suffix_length_and_value_type & 0b00000111;

        $prefix = '';
        if ($prefix_length > 0) {
            $prefix = substr($prev, 0, $prefix_length);
        }

        // this_name = prior_name[0..prefix_length] + suffix
        $name = $prefix . substr($block, $b, $suffix_length);
        $b += $suffix_length;

        [$update_index_delta, $b] = reftable_varint_decode($block, $b);
        switch ($value_type) {
            case 0x0:
                // 0x0: deletion; no value data (see transactions, below)
                if ($name === $ref) {
                    return [true, null];
                }
                break;
            case 0x1:
                // 0x1: one object name; value of the ref
                $hash = bin2hex(substr($block, $b, 20));
                $b += 20; // one hash

                if ($name === $ref) {
                    return [true, $hash];
                }
                break;
            case 0x2:
                // 0x2: two object names; value of the ref, peeled target
                $hash = bin2hex(substr($block, $b, 20));
                $b += 20; // two hashes

                $hash_peeled = bin2hex(substr($block, $b, 20));
                $b += 20;

                if ($name === $ref) {
                    return [true, $hash_peeled];
                }
                break;
            case 0x3:
                // 0x3: symbolic reference: varint( target_len ) target
                [$target_len, $b] = reftable_varint_decode($block, $b);
                $target = substr($block, $b, $target_len);
                $b += $target_len;

                if ($name === $ref) {
                    return reftable_get($target);
                }
                break;
        }

        $prev = $name;
    }

    return [false, null];
}

function rev_parse($ref) {
    // TODO: read .git/config and check for:
    //   core.repositoryformatversion == 1
    //   extensions.refstorage == "reftable"
    // https://git-scm.com/docs/repository-version
    // https://git-scm.com/docs/git-config
    if (is_dir(git_dir_path('reftable'))) {
        [$found, $hash] = reftable_get($ref);
        return $hash;
    }

    if ($ref === 'HEAD') {
        // TODO: check contents of HEAD to avoid infinite loop
        $head = trim(file_get_contents(git_dir_path('HEAD')));
        if (strpos($head, 'ref: ') === 0) {
            return rev_parse(substr($head, strlen('ref: ')));
        }
        return $head;
    }

    if (strpos($ref, 'refs/') === 0 && file_exists(git_dir_path($ref))) {
        return trim(file_get_contents(git_dir_path($ref)));
    }

    if (file_exists(git_dir_path('packed-refs'))) {
        $packed_refs = file_get_contents(git_dir_path('packed-refs'));
        foreach (explode("\n", trim($packed_refs)) as $line) {
            [$sha, $name] = explode(' ', $line, 2);
            if ($name === $ref) {
                return $sha;
            }
        }
    }

    return null;
}

function rev_parse_all($ref) {
    // TODO: check if object exists
    return rev_parse($ref) ?: rev_parse("refs/$ref") ?: rev_parse("refs/tags/$ref") ?: rev_parse("refs/heads/$ref");
}

ini_set('log_errors', 1);
ini_set('display_errors', 0);

switch ($argv[1]) {
    case 'cat-file': // -p
        $sha = $argv[2];
        var_dump(git_read_object($sha));
        break;
    case 'log': // TODO: -p
        $ref = isset($argv[2]) ? $argv[2] : 'HEAD';
        $sha = rev_parse_all($ref);
        if (!$sha) {
            throw new \RuntimeException("ref not found: $ref");
        }
        while ($sha) {
            $commit = git_read_object($sha);
            echo "$sha\n";
            var_dump($commit);
            $sha = isset($commit['headers']['parent']) ? $commit['headers']['parent'] : null;
        }
        break;
    case 'rev-parse':
        $ref = $argv[2];
        $sha = rev_parse_all($ref);
        if (!$sha) {
            throw new \RuntimeException("ref not found: $ref");
        }
        echo $sha . "\n";
        break;
    default:
        throw new \RuntimeException("unknown git subcommand: {$argv[1]}");
        break;
}
