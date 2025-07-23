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

const FILE_MODE_TREE = '40000';
const FILE_MODE_BLOB = '100644';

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

            $entry_sha = bin2hex(substr($body, 0, 20));
            $body = substr($body, 20);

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

function rev_parse($ref) {
    // TODO: support short SHA, extend it
    if (preg_match('#[0-9a-f]{40}#', $ref)) {
        return $ref;
    }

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
