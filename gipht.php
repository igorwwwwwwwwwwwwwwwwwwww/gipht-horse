<?php

namespace gipht;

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
function git_read_object_from_pack($sha) {
    foreach (glob('.git/objects/pack/*.pack') as $packfile) {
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
        var_dump($count);
    }
}

switch ($argv[1]) {
    case 'cat-file': // -p
        $sha = $argv[2];
        var_dump(git_read_object($sha));
        break;
}
