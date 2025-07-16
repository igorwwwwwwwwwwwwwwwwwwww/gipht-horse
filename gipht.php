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
    $path = sprintf('.git/objects/%s/%s', substr($sha, 0, 2), substr($sha, 2));

    if (!file_exists($path)) {
        return git_read_object_from_pack($sha);
    }

    $body = gzuncompress(file_get_contents($path));

    $header = substr($body, 0, strpos($body, "\0"));
    $body = substr($body, strlen($header)+1);

    [$type, $length] = explode(' ', $header);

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
function git_read_object_from_pack($sha) {
    // TODO: read packfile index to lookup the sha and get the offset into the packfile

    foreach (glob('.git/objects/pack/*.pack') as $packfile) {
        var_dump($packfile);

        $file = fopen($packfile, 'r');

        $magic = fread($file, 4);
        if ('PACK' !== $magic) {
            throw new \RuntimeException("invalid packfile header for $packfile");
        }
        $version = unpack('N', fread($file, 4))[1];
        if (2 !== $version) {
            throw new \RuntimeException("invalid packfile version for $packfile");
        }
        $count = unpack('N', fread($file, 4))[1];

        foreach (range(0, $count-1) as $i) {
            $byte = unpack('C', fread($file, 1))[1];
            $type = OBJ_TYPE_NAME[($byte >> 4) & 7];

            $length = $byte & 15;
            $shift = 4;
            while ($byte & 0x80) {
                $byte = unpack('C', fread($file, 1))[1];
                $length |= ($byte & 0x7f) << $shift;
                $shift += 7;
            }

            $body = $length > 0 ? fread($file, $length) : '';

            // TODO: handle deltified types ofs_delta and ref_delta

            $body = gzuncompress($body);
            var_dump([$type, $length, $body]);
        }
    }
}

switch ($argv[1]) {
    case 'cat-file': // -p
        $sha = $argv[2];
        var_dump(git_read_object($sha));
        break;
}
