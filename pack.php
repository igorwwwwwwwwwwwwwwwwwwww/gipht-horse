<?php

namespace gipht;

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

        $obj_idx = 0;
        // A table of sorted object names. These are packed together without offset values to reduce the cache footprint of the binary search for a specific object name.
        $previous_objects = 0;
        foreach ($fan_out_table as $byte => $objects) {
            for ($j = 0; $j < ($objects - $previous_objects); $j++) {
                $hash = bin2hex(fread($file, 20));
                if ($hash === $sha) {
                    $found = $obj_idx;
                    // we cannot break here because we must consume the whole table
                    // otherwise, we would have to seek to the end of the table
                }
                $obj_idx++;
            }
            $previous_objects = $objects;
        }
        $total_objects = $objects;
        // $total_objects = $fan_out_table[255];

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

    // TODO: read a larger buffer, write it into inflate, then use
    //       inflate_get_read_len() to check how many bytes were consumed.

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
