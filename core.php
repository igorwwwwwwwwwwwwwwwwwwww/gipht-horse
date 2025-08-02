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

// https://git-scm.com/book/en/v2/Git-Internals-Git-Objects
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

        $lines = explode("\n", $headers_raw);
        for ($i = 0; $i < sizeof($lines); $i++) {
            [$key, $val] = explode(' ', $lines[$i], 2);
            while (($lines[$i+1][0] ?? null) === ' ') {
                $val .= "\n" . substr($lines[$i+1], 1);
                $i++;
            }

            $headers[$key] ??= [];
            $headers[$key][] = $val;
        }

        return [
            'type' => $type,
            'length' => $length,
            'headers' => $headers,
            'message' => $message,
            'raw' => $body,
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

// https://git-scm.com/docs/git-rev-parse
//
// SPECIFYING REVISIONS
//   <sha1>, e.g. dae86e1950b1277e545cee180551750029cfe735, dae86e
//   <describeOutput>, e.g. v1.7.4.2-679-g3bee7fb
//   <refname>, e.g. master, heads/master, refs/heads/master
//   @
//   [<refname>]@{<date>}, e.g. master@{yesterday}, HEAD@{5 minutes ago}
//   <refname>@{<n>}, e.g. master@{1}
//   @{<n>}, e.g. @{1}
//   @{-<n>}, e.g. @{-1}
//   [<branchname>]@{upstream}, e.g. master@{upstream}, @{u}
//   [<branchname>]@{push}, e.g. master@{push}, @{push}
//   <rev>^[<n>], e.g. HEAD^, v1.5.1^0
//   <rev>~[<n>], e.g. HEAD~, master~3
//   <rev>^{<type>}, e.g. v0.99.8^{commit}
//   <rev>^{}, e.g. v0.99.8^{}
//   <rev>^{/<text>}, e.g. HEAD^{/fix nasty bug}
//   :/<text>, e.g. :/fix nasty bug
//   <rev>:<path>, e.g. HEAD:README, master:./README
//   :[<n>:]<path>, e.g. :0:README, :README
//
// SPECIFYING RANGES
//   <rev>
//   ^<rev>
//   <rev1>..<rev2>
//   <rev1>...<rev2>
//   <rev>^@, e.g. HEAD^@
//   <rev>^!, e.g. HEAD^!
//   <rev>^-<n>, e.g. HEAD^-, HEAD^-2
function rev_parse($rev) {
    // TODO: support short SHA, extend it
    if (preg_match('#[0-9a-f]{40}#', $rev)) {
        return $rev;
    }

    // @ alone is a shortcut for HEAD.
    if ($rev === '@') {
        return rev_parse('HEAD');
    }

    // TODO: read .git/config and check for:
    //   core.repositoryformatversion == 1
    //   extensions.refstorage == "reftable"
    // https://git-scm.com/docs/repository-version
    // https://git-scm.com/docs/git-config
    if (is_dir(git_dir_path('reftable'))) {
        [$found, $hash] = reftable_get($rev);
        return $hash;
    }

    if ($rev === 'HEAD') {
        // TODO: check contents of HEAD to avoid infinite loop
        $head = trim(file_get_contents(git_dir_path('HEAD')));
        if (strpos($head, 'ref: ') === 0) {
            return rev_parse(substr($head, strlen('ref: ')));
        }
        return $head;
    }

    if (strpos($rev, 'refs/') === 0 && file_exists(git_dir_path($rev))) {
        return trim(file_get_contents(git_dir_path($rev)));
    }

    if (file_exists(git_dir_path('packed-refs'))) {
        $packed_refs = file_get_contents(git_dir_path('packed-refs'));
        foreach (explode("\n", trim($packed_refs)) as $line) {
            [$sha, $name] = explode(' ', $line, 2);
            if ($name === $rev) {
                return $sha;
            }
        }
    }

    return null;
}

function rev_parse_all($rev) {
    // TODO: check if object exists
    return rev_parse($rev) ?: rev_parse("refs/$rev") ?: rev_parse("refs/tags/$rev") ?: rev_parse("refs/heads/$rev");
}

function list_refs() {
    if (is_dir(git_dir_path('reftable'))) {
        return add_ref_obj_types(reftable_list());
    }

    $refs = [];
    $seen = [];

    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(git_dir_path('refs')));
    foreach ($it as $file) {
        if ($file->isDir()) {
            continue;
        }
        $name = substr($file->getPath(), strlen(git_dir_path(''))) . '/' . $file->getFilename();
        $sha = trim(file_get_contents($file));

        $seen[$name] = true;
        $refs[] = [
            'name' => $name,
            'sha'  => $sha,
        ];
    }

    if (file_exists(git_dir_path('packed-refs'))) {
        $packed_refs = file_get_contents(git_dir_path('packed-refs'));
        foreach (explode("\n", trim($packed_refs)) as $line) {
            [$sha, $name] = explode(' ', $line, 2);
            $refs[] = [
                'name' => $name,
                'sha'  => $sha,
            ];
        }
    }

    return add_ref_obj_types($refs);
}

// TODO: optimize this, perhaps we can implement a mode in
//       git_read_object_data that does not read the body, just the type.
//       also, direct seeking in the pack file.
function add_ref_obj_types($refs) {
    foreach ($refs as $i => $ref) {
        $sha = $ref['sha'];
        [$found, $type, $length, $body] = git_read_object_data($sha);
        if (!$found) {
            [$found, $type, $length, $body] = git_read_object_data_from_pack($sha);
        }
        if (!$found) {
            throw new \RuntimeException("object not found: $sha");
        }
        $refs[$i]['type'] = $type;
    }
    return $refs;
}

function version() {
    return sprintf('gipht version 0.0.0-horse');
}
