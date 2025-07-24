<?php

namespace gipht;

// no support for optional value flags
// TODO: change these to be type specific
enum OptionType {
    case OPT_REQUIRED;
    case OPT_FLAG;
}

// TODO: compound short flags, e.g. -am 'commit msg'
// TODO: enforce short flags to be single char

function argv_opts($argv, $short_spec, $long_spec, $break_on_first_arg = false) {
    $args = [];
    $short = [];
    $long = [];
    $rest = [];

    while (sizeof($argv) > 0) {
        $arg = array_shift($argv);
        if ($arg === '--') {
            if ($break_on_first_arg) {
                $val = array_shift($argv);
                if ($val !== null) {
                    $args[] = $val;
                }
                $rest = array_merge($rest, ['--'], $argv);
                break;
            }
            $args = array_merge($args, $argv);
            break;
        } else if (strpos($arg, '--') === 0) {
            $key = substr($arg, 2);
            $val = null;
            if (strpos($key, '=') !== false) {
                [$key, $val] = explode('=', $key, 2);
            }
            if (!isset($long_spec[$key])) {
                throw new \InvalidArgumentException("unsupported option $key");
            }
            if ($long_spec[$key] === OptionType::OPT_REQUIRED && $val === null) {
                $val = array_shift($argv);
            }
            switch ($long_spec[$key]) {
                case OptionType::OPT_REQUIRED:
                    if ($val === null) {
                        throw new \InvalidArgumentException("expected value for option $key");
                    }
                    break;
                case OptionType::OPT_FLAG:
                    if ($val === 'true') {
                        $val = true;
                    } else if ($val === 'false') {
                        $val = false;
                    } else if ($val === null) {
                        $val = true;
                    }
                    if (!is_bool($val)) {
                        throw new \InvalidArgumentException("expect boolean value for option $key");
                    }
                    break;
            }
            $long[$key] = $val;
        } else if (strpos($arg, '-') === 0) {
            $key = substr($arg, 1);
            $val = null;
            if (strpos($key, '=') !== false) {
                [$key, $val] = explode('=', $key, 2);
            }
            if (!isset($short_spec[$key])) {
                throw new \InvalidArgumentException("unsupported option $key");
            }
            if ($short_spec[$key] === OptionType::OPT_REQUIRED && $val === null) {
                $val = array_shift($argv);
            }
            switch ($short_spec[$key]) {
                case OptionType::OPT_REQUIRED:
                    if ($val === null) {
                        throw new \InvalidArgumentException("expected value for option $key");
                    }
                    break;
                case OptionType::OPT_FLAG:
                    if ($val === 'true') {
                        $val = true;
                    } else if ($val === 'false') {
                        $val = false;
                    } else if ($val === null) {
                        $val = true;
                    }
                    if (!is_bool($val)) {
                        throw new \InvalidArgumentException("expect boolean value for option $key");
                    }
                    break;
            }
            $short[$key] = $val;
        } else {
            if ($break_on_first_arg) {
                $args[] = $arg;
                $rest = array_merge($rest, $argv);
                break;
            }
            $args[] = $arg;
        }
    }

    return [$args, $short, $long, $rest];
}
