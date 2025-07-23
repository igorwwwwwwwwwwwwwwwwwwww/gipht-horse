<?php

namespace gipht;

function diff_commits($commit_a, $commit_b) {
    $tree_a = $commit_a ? git_read_object($commit_a['headers']['tree']) : null;
    $tree_b = $commit_b ? git_read_object($commit_b['headers']['tree']) : null;
    return diff_trees($tree_a, $tree_b);
}

function diff_trees($tree_a, $tree_b, $path_prefix = '') {
    $entries_by_name_a = [];
    if ($tree_a) {
        // var_dump('tree_a');
        // var_dump($tree_a);
        foreach ($tree_a['entries'] as $entry) {
            $entries_by_name_a[$entry['name']] = $entry;
        }
    }

    $entries_by_name_b = [];
    if ($tree_b) {
        // var_dump('tree_b');
        // var_dump($tree_b);
        foreach ($tree_b['entries'] as $entry) {
            $entries_by_name_b[$entry['name']] = $entry;
        }
    }

    $diffs = [];

    $names = array_unique(array_merge(array_keys($entries_by_name_a), array_keys($entries_by_name_b)));
    sort($names);
    foreach ($names as $name) {
        $obj_a = isset($entries_by_name_a[$name]) ? git_read_object($entries_by_name_a[$name]['sha']) : null;
        $obj_b = isset($entries_by_name_b[$name]) ? git_read_object($entries_by_name_b[$name]['sha']) : null;

        $diffs += diff_objects($obj_a, $obj_b, $path_prefix . '/' . $name);
    }

    return $diffs;
}

function diff_objects($obj_a, $obj_b, $path_prefix = '') {
    $diffs = [];

    if (!$obj_a) {
        // new file or directory
        foreach (diff_maybe_walk_tree($obj_b, $path_prefix) as $path => $blob) {
            $diffs[$path] = diff_blobs(null, $blob, $path);
        }
    } else if (!$obj_b) {
        // deleted file or directory
        foreach (diff_maybe_walk_tree($obj_a, $path_prefix) as $path => $blob) {
            $diffs[$path] = diff_blobs($blob, null, $path);
        }
    } else if ($obj_a['type'] !== $obj_b['type']) {
        // tree replaced with blob OR blob replaced with tree
        foreach (diff_maybe_walk_tree($obj_a, $path_prefix) as $path => $blob) {
            $diffs[$path] = diff_blobs($blob, null, $path);
        }
        foreach (diff_maybe_walk_tree($obj_b, $path_prefix) as $path => $blob) {
            $diffs[$path] = diff_blobs(null, $blob, $path);
        }
    } else if ($obj_a !== $obj_b) {
        // entries have the same type, contents differ
        if ($obj_a['type'] === 'blob') {
            // compare blobs
            $diffs[$path_prefix] = diff_blobs($obj_a, $obj_b, $path_prefix);
        } else {
            // compare trees
            $diffs += diff_trees($obj_a, $obj_b, $path_prefix);
        }
    } else {
        // entries are the same
    }

    return $diffs;
}

function diff_blobs($obj_a, $obj_b, $path_prefix = '', $context = 3) {
    // TODO: implement proper diffing, including context
    // https://en.wikipedia.org/wiki/Longest_common_subsequence#Code_for_the_dynamic_programming_solution

    if (!$obj_a) {
        return [['+', $obj_b['body']]];
    }

    if (!$obj_b) {
        return [['-', $obj_a['body']]];
    }

    $lines_a = explode("\n", $obj_a['body']);
    $lines_b = explode("\n", $obj_b['body']);

    $i = 0;
    while ($i < sizeof($lines_a) && $i < sizeof($lines_b) && $lines_a[$i] === $lines_b[$i]) {
        $i++;
    }
    $start = $i;

    $end_a = sizeof($lines_a)-1;
    $end_b = sizeof($lines_b)-1;
    while ($end_a > $start && $end_b > $start && $lines_a[$end_a] === $lines_b[$end_b]) {
        $end_a--;
        $end_b--;
    }

    $hunks = [];

    for ($i = max($start-$context, 0); $i < $start; $i++) {
        $hunks[] = [' ', $lines_a[$i]];
    }
    for ($i = $start; $i < $end_a; $i++) {
        $hunks[] = ['-', $lines_a[$i]];
    }
    for ($i = $start; $i < $end_b; $i++) {
        $hunks[] = ['+', $lines_b[$i]];
    }
    for ($i = $end_a+1; $i < min($end_a + $context + 1, sizeof($lines_a)-1); $i++) {
        $hunks[] = [' ', $lines_a[$i]];
    }

    return $hunks;
}

// take a blob or tree and return (recursively) flattened map of blobs
function diff_maybe_walk_tree($obj, $path_prefix) {
    switch ($obj['type']) {
        case 'blob':
            return [$path_prefix => $obj];
        case 'tree':
            $blob_map = [];
            foreach ($obj['entries'] as $entry) {
                $nested = git_read_object($entry['sha']);
                if ($nested['type'] === 'blob') {
                    $blob_map[$path_prefix . '/' . $entry['name']] = $nested;
                } else {
                    $blob_map += diff_maybe_walk_tree($nested, $path_prefix . '/', $entry['name']);
                }
            }
            return $blob_map;
        default:
            throw new \InvalidArgumentException("invalid object type {$obj['type']}, must be blob or tree");
    }
}

const ANSI_COLOR_RED = "\033[31m";
const ANSI_COLOR_GREEN = "\033[32m";
const ANSI_COLOR_YELLOW = "\033[93m";
const ANSI_COLOR_RESET = "\033[0m";

const OP_TO_ANSI_COLOR = [
    '-' => ANSI_COLOR_RED,
    '+' => ANSI_COLOR_GREEN,
];

function render_diff($path, $diff) {
    $rendered = [];

    $path = ltrim($path, '/');
    $rendered[] = "diff --git a/$path b/$path";
    $rendered[] = "index ...";
    $rendered[] = "--- a/$path";
    $rendered[] = "+++ b/$path";
    // @@ -106,6 +106,9 @@ function git_read_object_data_from_pack($sha) {

    foreach ($diff as $hunk) {
        [$op, $body] = $hunk;

        $lines = explode("\n", rtrim($body));
        $lines = array_map(fn ($line) => "$op$line", $lines);
        $body = implode("\n", $lines);

        if (isset(OP_TO_ANSI_COLOR[$op])) {
            $rendered[] = sprintf('%s%s%s', OP_TO_ANSI_COLOR[$op], $body, ANSI_COLOR_RESET);
        } else {
            $rendered[] = sprintf('%s', $body);
        }
    }

    return implode("\n", $rendered);
}
