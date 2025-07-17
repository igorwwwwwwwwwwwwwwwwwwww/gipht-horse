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

// TODO: stream content, maybe use stream wrapper
function git_read_object($sha) {
    [$found, $type, $length, $body] = git_read_object_data($sha);

    if (!$found) {
        [$found, $type, $length, $body] = git_read_object_data_from_pack($sha);
    }

    if (!$found) {
        throw new \RuntimeException("object not found: $sha");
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
    $path = sprintf('.git/objects/%s/%s', substr($sha, 0, 2), substr($sha, 2));

    if (!file_exists($path)) {
        return [false, null, null, null];
    }

    $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
    $body = inflate_add(file_get_contents($path), $body);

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
    foreach (glob('.git/objects/pack/*.idx') as $packfile_idx) {
        var_dump($packfile_idx);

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
                    var_dump($hash, $sha);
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
            var_dump('hash not found, continue');
            continue;
        }

        // A table of 4-byte CRC32 values of the packed object data. This is new in v2 so compressed data can be copied directly from pack to pack during repacking without undetected data corruption.
        // TODO: seek past this, 4*256
        for ($i = 0; $i < $total_objects; $i++) {
            // ignore for now
            $crc = unpack('N', fread($file, 4))[1];
        }

        // A table of 4-byte offset values (in network byte order). These are usually 31-bit pack file offsets, but large offsets are encoded as an index into the next table with the msbit set.
        // TODO: seek directly to 4*obj
        for ($i = 0; $i < $total_objects; $i++) {
            $offset = unpack('N', fread($file, 4))[1];
            if ($offset & (1<<31)) {
                throw new \RuntimeException('64-bit offset not implemented');
            }
            if ($i === $found) {
                return [true, basename($packfile_idx, '.idx'), $offset];
            }
        }

        // A table of 8-byte offset entries (empty for pack files less than 2 GiB). Pack files are organized with heavily used objects toward the front, so most object references should not need to refer to this table.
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

    $packfile = ".git/objects/pack/$basename.pack";

    $file = fopen($packfile, 'r');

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

    if ($type === 'ofs_delta' || $type === 'ref_delta') {
        throw new \RuntimeException("unsupported object type $type");
    }

    $body = '';
    if ($length > 0) {
        $body = fread($file, $length);

        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        $body = inflate_add($inflate, $body);
    }

    return [true, $type, $length, $body];
}

switch ($argv[1]) {
    case 'cat-file': // -p
        $sha = $argv[2];
        var_dump(git_read_object($sha));
        break;
}
