<?php

namespace gipht;

const REFTABLE_HEADER_LENGTH = 24;
const REFTABLE_FOOTER_LENGTH = REFTABLE_HEADER_LENGTH + 8 + 8 + 8 + 8 + 8 + 4;

function reftable_varint_decode($buf, $b) {
    $byte = unpack('C', $buf[$b++])[1];
    $val = $byte & 0x7f;
    while ($byte & 0x80) {
        $byte = unpack('C', $buf[$b++])[1];
        $val = (($val + 1) << 7) | ($byte & 0x7f);
    }
    return [$val, $b];
}

// reftable
// https://git-scm.com/docs/reftable
function reftable_get($ref) {
    $tables = explode("\n", trim(file_get_contents(git_dir_path('reftable/tables.list'))));
    foreach (array_reverse($tables) as $filename) {
        foreach (reftable_scan_file($filename) as $record) {
            $record_type = array_shift($record);
            switch ($record_type) {
                case 0x0:
                    [$name] = $record;
                    if ($ref === $name) {
                        return [true, null];
                    }
                    break;
                case 0x1:
                    [$name, $hash] = $record;
                    if ($ref === $name) {
                        return [true, $hash];
                    }
                    break;
                case 0x2:
                    [$name, $hash, $hash_peeled] = $record;
                    if ($ref === $name) {
                        return [true, $hash_peeled];
                    }
                    break;
                case 0x3:
                    [$name, $target] = $record;
                    if ($ref === $name) {
                        return reftable_get($target);
                    }
                    break;
            }
        }
    }

    return [false, null];
}

function reftable_list() {
    $refs = [];
    $seen = [];

    $tables = explode("\n", trim(file_get_contents(git_dir_path('reftable/tables.list'))));
    foreach (array_reverse($tables) as $filename) {
        foreach (reftable_scan_file($filename) as $record) {
            $record_type = array_shift($record);
            $name = array_shift($record);
            if ($seen[$name] ?? null) {
                continue;
            }
            $seen[$name] = true;

            switch ($record_type) {
                case 0x0:
                    break;
                case 0x1:
                    [$hash] = $record;
                    $refs[] = [
                        'name' => $name,
                        'sha'  => $hash,
                    ];
                    break;
                case 0x2:
                    [$hash, $hash_peeled] = $record;
                    $refs[] = [
                        'name' => $name,
                        'sha'  => $hash_peeled,
                    ];
                    break;
                case 0x3:
                    [$target] = $record;
                    [$found, $hash] = reftable_get($target);
                    if (!$found) {
                        throw new \RuntimeException("could not find symref target $target");
                    }
                    $refs[] = [
                        'name' => $name,
                        'sha'  => $hash,
                    ];
                    break;
            }
        }
    }

    return $refs;
}

function reftable_scan_file($filename) {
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

                yield from reftable_scan_ref_block($block, $block_len, $additional_block_offset);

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
}

function reftable_scan_ref_block($block, $block_len, $additional_block_offset) {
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

        if ($name === '') {
            continue;
        }

        [$update_index_delta, $b] = reftable_varint_decode($block, $b);
        switch ($value_type) {
            case 0x0:
                // 0x0: deletion; no value data (see transactions, below)
                yield [$value_type, $name];
                break;
            case 0x1:
                // 0x1: one object name; value of the ref
                $hash = bin2hex(substr($block, $b, 20));
                $b += 20; // one hash

                yield [$value_type, $name, $hash];
                break;
            case 0x2:
                // 0x2: two object names; value of the ref, peeled target
                $hash = bin2hex(substr($block, $b, 20));
                $b += 20; // two hashes

                $hash_peeled = bin2hex(substr($block, $b, 20));
                $b += 20;

                yield [$value_type, $name, $hash, $hash_peeled];
                break;
            case 0x3:
                // 0x3: symbolic reference: varint( target_len ) target
                [$target_len, $b] = reftable_varint_decode($block, $b);
                $target = substr($block, $b, $target_len);
                $b += $target_len;

                yield [$value_type, $name, $target];
                break;
        }

        $prev = $name;
    }
}
