<?php

namespace gipht;

function diff_commits($commit_a, $commit_b) {
    $tree_a = $commit_a ? git_read_object($commit_a['headers']['tree'][0]) : null;
    $tree_b = $commit_b ? git_read_object($commit_b['headers']['tree'][0]) : null;
    return diff_trees($tree_a, $tree_b);
}

function diff_trees($tree_a, $tree_b, $path_prefix = '') {
    $entries_by_name_a = [];
    if ($tree_a) {
        foreach ($tree_a['entries'] as $entry) {
            $entries_by_name_a[$entry['name']] = $entry;
        }
    }

    $entries_by_name_b = [];
    if ($tree_b) {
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

function diff_blobs($obj_a, $obj_b, $path_prefix = '', $context = 3) {
    if (!$obj_a) {
        return [['+', trim_trailing_newline($obj_b['body'])]];
    }

    if (!$obj_b) {
        return [['-', trim_trailing_newline($obj_a['body'])]];
    }

    $lines_a = explode("\n", trim_trailing_newline($obj_a['body']));
    $lines_b = explode("\n", trim_trailing_newline($obj_b['body']));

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

    $a = array_slice($lines_a, $start, $end_a-$start+1);
    $b = array_slice($lines_b, $start, $end_b-$start+1);
    $table = lcs_table($a, $b);

    $result = lcs_diff($table, $a, $b);
    $groups = lcs_group_result($result);

    // add prefix and suffix back
    $groups = array_merge(
        [[' ', array_slice($lines_a, 0, $start)]],
        $groups,
    );
    $groups = array_merge(
        $groups,
        [[' ', array_slice($lines_a, $end_a+1)]],
    );
    $groups = concat_groups($groups);

    $lineno_new = 1;
    $lineno_old = 1;

    foreach ($groups as $i => [$op, $lines]) {
        $first = $i === 0;
        $last = $i === sizeof($groups)-1;
        if ($op === '-' || $op === '+') {
            if ($first) {
                $hunks[] = ['@', "@ -$lineno_new +$lineno_old @@"];
            }
            $hunks[] = [$op, implode("\n", $lines)];
        }

        switch ($op) {
            case '-':
                $lineno_old += sizeof($lines);
                break;
            case '+':
                $lineno_new += sizeof($lines);
                break;
            case ' ':
                $lineno_new += sizeof($lines);
                $lineno_old += sizeof($lines);
                break;
        }

        $lineno_new_display = $lineno_new - $context;
        $lineno_old_display = $lineno_old - $context;

        if ($op === ' ') {
            if ($first) {
                $hunks[] = ['@', "@ -$lineno_new_display +$lineno_old_display @@"];
                $hunks[] = [' ', implode("\n", array_slice($lines, -$context))];
            } else if (sizeof($lines) > $context*2) {
                $hunks[] = [' ', implode("\n", array_slice($lines, 0, $context))];
                if (!$last) {
                    $hunks[] = ['@', "@ -$lineno_new_display +$lineno_old_display @@"];
                    $hunks[] = [' ', implode("\n", array_slice($lines, -$context))];
                }
            } else {
                $hunks[] = [' ', implode("\n", array_slice($lines, 0, $context))];
            }
        }
    }

    return $hunks;
}

// https://en.wikipedia.org/wiki/Longest_common_subsequence#Code_for_the_dynamic_programming_solution
// https://github.com/bokuweb/lcs-diff-rs/blob/master/src/lib.rs#L17
function lcs_table($old, $new) {
    $new_len = sizeof($new);
    $old_len = sizeof($old);
    $table = array_fill(0, $new_len+1, array_fill(0, $old_len+1, 0));
    for ($i = 0; $i < $new_len; $i++) {
        $n = $new_len - $i - 1;
        $table[$n][$old_len] = 0;
        for ($j = 0; $j < $old_len; $j++) {
            $o = $old_len - $j - 1;
            if ($n == -1 || $o == -1) {
                exit;
            }
            if ($new[$n] === $old[$o]) {
                $table[$n][$o] = $table[$n+1][$o+1] + 1;
            } else {
                $table[$n][$o] = max($table[$n+1][$o], $table[$n][$o+1]);
            }
        }
    }
    return $table;
}

// TODO: prefer moving blocks surrounded by whitespace, e.g.
//   -}
//   -
//   -function () {
//    }
// should be:
//   -function () {
//   -}
//   -
function lcs_diff($table, $old, $new) {
    $result = [];
    $new_len = sizeof($new);
    $old_len = sizeof($old);

    $o = 0;
    $n = 0;

    while (true) {
        if ($n >= $new_len || $o >= $old_len) {
            break;
        }

        if ($old[$o] === $new[$n]) {
            $result[] = [' ', $new[$n]];
            $n++;
            $o++;
        } else if ($table[$n+1][$o] > $table[$n][$o+1]) {
            $result[] = ['+', $new[$n]];
            $n++;
        } else {
            $result[] = ['-', $old[$o]];
            $o++;
        }
    }

    while ($n < $new_len) {
        $result[] = ['+', $new[$n]];
        $n++;
    }

    while ($o < $old_len) {
        $result[] = ['-', $old[$o]];
        $o++;
    }

    return $result;
}

function lcs_group_result($diff_result) {
    $groups = [];

    $group_op = null;
    $group = [];
    foreach ($diff_result as [$op, $line]) {
        if (!$group_op) {
            $group_op = $op;
            $group = [$line];
        } else if ($op === $group_op) {
            $group[] = $line;
        } else {
            $groups[] = [$group_op, $group];
            $group_op = $op;
            $group = [$line];
        }
    }

    if (sizeof($group) != 0) {
        $groups[] = [$group_op, $group];
    }

    return $groups;
}

// when merging groups (e.g. common prefix and suffix),
// we may end up with entries of the same op that are adjacent.
// they should be merged.
function concat_groups($groups) {
    $merged = [];
    for ($i = 0; $i < sizeof($groups); $i++) {
        if (isset($groups[$i+1]) && $groups[$i+1][0] === $groups[$i][0]) {
            $merged[] = [
                $groups[$i][0],
                array_merge($groups[$i][1], $groups[$i+1][1]),
            ];
            $i++;
        } else {
            $merged[] = $groups[$i];
        }
    }
    return $merged;
}

const ANSI_COLOR_RED    = "\033[31m";
const ANSI_COLOR_GREEN  = "\033[32m";
const ANSI_COLOR_CYAN   = "\033[36m";
const ANSI_COLOR_YELLOW = "\033[93m";
const ANSI_COLOR_RESET  = "\033[0m";

function colorize($str, $color, $no_color) {
    if ($no_color) {
        return $str;
    }

    return sprintf('%s%s%s', $color, $str, ANSI_COLOR_RESET);
}

const OP_TO_ANSI_COLOR = [
    '-' => ANSI_COLOR_RED,
    '+' => ANSI_COLOR_GREEN,
    '@' => ANSI_COLOR_CYAN,
];

function render_diff($path, $diff, $no_color) {
    $rendered = [];

    $path = ltrim($path, '/');
    $rendered[] = "diff --git a/$path b/$path";
    $rendered[] = "index ...";
    $rendered[] = "--- a/$path";
    $rendered[] = "+++ b/$path";

    foreach ($diff as $hunk) {
        [$op, $body] = $hunk;

        $lines = explode("\n", $body);
        foreach ($lines as $line) {
            if (isset(OP_TO_ANSI_COLOR[$op])) {
                $rendered[] = colorize("$op$line", OP_TO_ANSI_COLOR[$op], $no_color);
            } else {
                $rendered[] = "$op$line";
            }
        }
    }

    return implode("\n", $rendered);
}

function trim_trailing_newline($body) {
    return rtrim($body, "\n");
}
