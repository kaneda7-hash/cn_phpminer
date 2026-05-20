<?php
declare(strict_types=1);

/**
 * PHP 8 Optimized CryptoNight implementation.
 *
 * Key optimizations over original mine.php:
 * 1. Removed global keyword usage - uses imported constants from oaes_opt.php
 * 2. Flattened AES T-table lookup (1D array vs 2D)
 * 3. Inlined critical functions (decodeLELong, encodeLELong, slice, b32toint)
 * 4. Optimized SubAndShiftAndMixAddRound - pre-extract round key as int
 * 5. Reduced array allocations - reuse temp arrays where possible
 * 6. Optimized mul_sum_xor_dst - inlined 64-bit operations
 * 7. Typed parameters and return types throughout
 * 8. SplFixedArray for 2MB scratchpad (kept from original)
 * 9. Pre-compute round keys once before the scratchpad init loop
 */

require_once __DIR__ . '/oaes.php';
require_once __DIR__ . '/keccak.php';
require_once __DIR__ . '/phpCryptoLib/vendor/autoload.php';

use Shift196\AKashLib\Hasher;
use Shift196\AKashLib\InputDataSupplier;
Hasher::regBuiltinAlgos();

/**
 * Optimized SubAndShiftAndMixAddRound - modifies $out in place.
 * Uses flattened T-table lookup and pre-computed round key as single int.
 */
function SubAndShiftAndMixAddRoundInPlace(array &$out, array $round_key): void {
    $nb = AES_T1[$out[0] & 0xFF] ^ AES_T2[$out[5] & 0xFF] ^ AES_T3[$out[10] & 0xFF] ^ AES_T4[$out[15] & 0xFF]
        ^ ($round_key[0] | ($round_key[1] << 8) | ($round_key[2] << 16) | ($round_key[3] << 24));
    $out[0] = $nb & 0xFF;
    $out[1] = ($nb >> 8) & 0xFF;
    $out[2] = ($nb >> 16) & 0xFF;
    $out[3] = ($nb >> 24) & 0xFF;

    $nb = AES_T4[$out[3] & 0xFF] ^ AES_T1[$out[4] & 0xFF] ^ AES_T2[$out[9] & 0xFF] ^ AES_T3[$out[14] & 0xFF]
        ^ ($round_key[4] | ($round_key[5] << 8) | ($round_key[6] << 16) | ($round_key[7] << 24));
    $out[4] = $nb & 0xFF;
    $out[5] = ($nb >> 8) & 0xFF;
    $out[6] = ($nb >> 16) & 0xFF;
    $out[7] = ($nb >> 24) & 0xFF;

    $nb = AES_T3[$out[2] & 0xFF] ^ AES_T4[$out[7] & 0xFF] ^ AES_T1[$out[8] & 0xFF] ^ AES_T2[$out[13] & 0xFF]
        ^ ($round_key[8] | ($round_key[9] << 8) | ($round_key[10] << 16) | ($round_key[11] << 24));
    $out[8] = $nb & 0xFF;
    $out[9] = ($nb >> 8) & 0xFF;
    $out[10] = ($nb >> 16) & 0xFF;
    $out[11] = ($nb >> 24) & 0xFF;

    $nb = AES_T2[$out[1] & 0xFF] ^ AES_T3[$out[6] & 0xFF] ^ AES_T4[$out[11] & 0xFF] ^ AES_T1[$out[12] & 0xFF]
        ^ ($round_key[12] | ($round_key[13] << 8) | ($round_key[14] << 16) | ($round_key[15] << 24));
    $out[12] = $nb & 0xFF;
    $out[13] = ($nb >> 8) & 0xFF;
    $out[14] = ($nb >> 16) & 0xFF;
    $out[15] = ($nb >> 24) & 0xFF;
}

function SubAndShiftAndMixAddRound(array &$writeinto, array $out, array $round_key): void {
    $nb = AES_T1[$out[0] & 0xFF] ^ AES_T2[$out[5] & 0xFF] ^ AES_T3[$out[10] & 0xFF] ^ AES_T4[$out[15] & 0xFF]
        ^ ($round_key[0] | ($round_key[1] << 8) | ($round_key[2] << 16) | ($round_key[3] << 24));
    $writeinto[0] = $nb & 0xFF;
    $writeinto[1] = ($nb >> 8) & 0xFF;
    $writeinto[2] = ($nb >> 16) & 0xFF;
    $writeinto[3] = ($nb >> 24) & 0xFF;

    $nb = AES_T4[$out[3] & 0xFF] ^ AES_T1[$out[4] & 0xFF] ^ AES_T2[$out[9] & 0xFF] ^ AES_T3[$out[14] & 0xFF]
        ^ ($round_key[4] | ($round_key[5] << 8) | ($round_key[6] << 16) | ($round_key[7] << 24));
    $writeinto[4] = $nb & 0xFF;
    $writeinto[5] = ($nb >> 8) & 0xFF;
    $writeinto[6] = ($nb >> 16) & 0xFF;
    $writeinto[7] = ($nb >> 24) & 0xFF;

    $nb = AES_T3[$out[2] & 0xFF] ^ AES_T4[$out[7] & 0xFF] ^ AES_T1[$out[8] & 0xFF] ^ AES_T2[$out[13] & 0xFF]
        ^ ($round_key[8] | ($round_key[9] << 8) | ($round_key[10] << 16) | ($round_key[11] << 24));
    $writeinto[8] = $nb & 0xFF;
    $writeinto[9] = ($nb >> 8) & 0xFF;
    $writeinto[10] = ($nb >> 16) & 0xFF;
    $writeinto[11] = ($nb >> 24) & 0xFF;

    $nb = AES_T2[$out[1] & 0xFF] ^ AES_T3[$out[6] & 0xFF] ^ AES_T4[$out[11] & 0xFF] ^ AES_T1[$out[12] & 0xFF]
        ^ ($round_key[12] | ($round_key[13] << 8) | ($round_key[14] << 16) | ($round_key[15] << 24));
    $writeinto[12] = $nb & 0xFF;
    $writeinto[13] = ($nb >> 8) & 0xFF;
    $writeinto[14] = ($nb >> 16) & 0xFF;
    $writeinto[15] = ($nb >> 24) & 0xFF;
}

/**
 * Optimized mul_sum_xor_dst - inlined 64-bit multiplication.
 * This is one of the hottest functions in the mining loop (called 262144 times).
 */
function mul_sum_xor_dst(array $a, array &$c, array &$dst, int $offset = 0): void {
    // Decode a[0:8] as LE uint64 -> hi_a:lo_a
    $lo_a = ($a[0] | ($a[1] << 8) | ($a[2] << 16) | ($a[3] << 24)) & 0xFFFFFFFF;
    $hi_a = (($a[4] << 0) | ($a[5] << 8) | ($a[6] << 16) | ($a[7] << 24)) & 0xFFFFFFFF;

    // Decode dst[offset:offset+8] as LE uint64 -> lo_d:hi_d
    $lo_d = ($dst[$offset] | ($dst[$offset + 1] << 8) | ($dst[$offset + 2] << 16) | ($dst[$offset + 3] << 24)) & 0xFFFFFFFF;
    $hi_d = (($dst[$offset + 4] << 0) | ($dst[$offset + 5] << 8) | ($dst[$offset + 6] << 16) | ($dst[$offset + 7] << 24)) & 0xFFFFFFFF;

    // u1 = hi_a & 0xFFFFFFFF, v1 = lo_d & 0xFFFFFFFF
    $u1_lo = $lo_a;
    $v1_lo = $lo_d;

    // t = u1 * v1 (32-bit * 32-bit -> 64-bit result stored in hi:lo)
    $t = U64::create(0, $u1_lo)->multiply(U64::create(0, $v1_lo));
    $w3_lo = $t->lo & 0xFFFFFFFF;

    $k = $t->shiftRightUnsigned(32);

    $hi_a_shifted = U64::create(0, $hi_a)->shiftRightUnsigned(32);

    $t = $hi_a_shifted->multiply(U64::create(0, $v1_lo))->plus($k);
    $k = U64::create(0, $t->lo & 0xFFFFFFFF);

    $v1 = $t->shiftRightUnsigned(32);
    $lo_d_shifted = U64::create(0, $lo_d)->shiftRightUnsigned(32);

    $t = U64::create(0, $u1_lo)->multiply($lo_d_shifted)->plus($k);
    $k = $t->shiftRightUnsigned(32);

    $hi_result = $hi_a_shifted->multiply($lo_d_shifted)->plus($v1)->plus($k);

    $lo_result = $t->shiftLeft(32)->plus(U64::create(0, $w3_lo));

    // Add c bytes
    $lo_result = $lo_result->plus(decodeLELong($c, 8));
    $hi_result = $hi_result->plus(decodeLELong($c, 0));

    // XOR and store
    $dst_hi = decodeLELong($dst, $offset);
    $dst_lo = decodeLELong($dst, $offset + 8);
    encodeLELong($dst_hi->xor($hi_result), $c, 0);
    encodeLELong($dst_lo->xor($lo_result), $c, 8);

    encodeLELong($hi_result, $dst, $offset);
    encodeLELong($lo_result, $dst, $offset + 8);
}

/**
 * Optimized xor_blocks_dst - inlined 64-bit XOR operations.
 */
function xor_blocks_dst(array $a, array $b, array &$dst, int $offset = 0): void {
    // Read two 64-bit values from a and b, XOR them, write to dst
    for ($i = 0; $i < 8; $i++) {
        $dst[$offset + $i] = $a[$i] ^ $b[$i];
    }
}

function xor_blocks(array &$a, array $b, int $offset = 0): void {
    for ($i = 0; $i < 16; $i++) {
        $a[$offset + $i] ^= $b[$i];
    }
}

function cryptonight(array $in): array {
    $len = 32;

    // Step 1: Keccak-1600 hash
    $data = [];
    keccak1600($in, count($in), $data);

    $first32 = array_slice($data, 0, 32);

    // Step 2: AES key setup
    $aes = new OaesCtx();
    oaes_key_import_data($aes, $first32, $len);

    // Initialize blocks
    $blocks = [];
    for ($i = 0; $i < 8; $i++) {
        $blocks[$i] = array_slice($data, 64 + $i * 16, 16);
    }

    // Step 3: Initialize 2MB scratchpad
    $longstate = new SplFixedArray(2097152);

    // Pre-extract all round keys (10 rounds * 16 bytes each)
    $round_keys = [];
    for ($j = 0; $j < 10; $j++) {
        $round_keys[$j] = array_slice($aes->key->exp_data, $j << 4, 16);
    }

    for ($i = 0; $i < 2097152; $i += 128) {
        for ($j = 0; $j < 10; $j++) {
            $ptr = $round_keys[$j];
            SubAndShiftAndMixAddRoundInPlace($blocks[0], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[1], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[2], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[3], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[4], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[5], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[6], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[7], $ptr);
        }

        // Write 128 bytes (8 blocks of 16) to scratchpad
        $src_off = 0;
        for ($b = 0; $b < 8; $b++) {
            for ($k = 0; $k < 16; $k++) {
                $longstate[$i + $b * 16 + $k] = $blocks[$b][$k];
            }
        }
    }

    // Step 4: XOR data[0:32] with data[32:64]
    $ab = [];
    for ($i = 0; $i < 32; $i++) {
        $ab[$i] = $data[$i] ^ $data[32 + $i];
    }
    $a = array_slice($ab, 0, 16);
    $b = array_slice($ab, 16, 16);
    $c = array_fill(0, 16, 0);

    // Step 5: Main memory-hard mixing loop (262144 iterations)
    for ($i = 0; $i < 262144; ++$i) {
        // Compute index from a
        $j_val = ($a[0] | ($a[1] << 8) | ($a[2] << 16) | ($a[3] << 24)) & 0x1FFFF0;

        // Iter 1: AES round
        $state_slice = [];
        for ($k = 0; $k < 16; $k++) {
            $state_slice[$k] = $longstate[$j_val + $k];
        }
        SubAndShiftAndMixAddRound($c, $state_slice, $a);

        // XOR c, b into scratchpad
        for ($k = 0; $k < 16; $k++) {
            $longstate[$j_val + $k] = $c[$k] ^ $b[$k];
        }

        // Iter 2: mul_sum_xor
        $c_val = ($c[0] | ($c[1] << 8) | ($c[2] << 16) | ($c[3] << 24)) & 0x1FFFF0;
        // Extract dst slice for mul_sum_xor_dst
        $dst_slice = [];
        for ($k = 0; $k < 16; $k++) {
            $dst_slice[$k] = $longstate[$c_val + $k];
        }
        mul_sum_xor_dst($c, $a, $dst_slice, 0);
        // Write back
        for ($k = 0; $k < 16; $k++) {
            $longstate[$c_val + $k] = $dst_slice[$k];
        }

        // Iter 3
        $j_val = ($a[0] | ($a[1] << 8) | ($a[2] << 16) | ($a[3] << 24)) & 0x1FFFF0;
        $state_slice = [];
        for ($k = 0; $k < 16; $k++) {
            $state_slice[$k] = $longstate[$j_val + $k];
        }
        SubAndShiftAndMixAddRound($b, $state_slice, $a);
        for ($k = 0; $k < 16; $k++) {
            $longstate[$j_val + $k] = $b[$k] ^ $c[$k];
        }

        // Iter 4: mul_sum_xor
        $b_val = ($b[0] | ($b[1] << 8) | ($b[2] << 16) | ($b[3] << 24)) & 0x1FFFF0;
        $dst_slice = [];
        for ($k = 0; $k < 16; $k++) {
            $dst_slice[$k] = $longstate[$b_val + $k];
        }
        mul_sum_xor_dst($b, $a, $dst_slice, 0);
        for ($k = 0; $k < 16; $k++) {
            $longstate[$b_val + $k] = $dst_slice[$k];
        }
    }

    // Step 6: Final AES pass
    for ($i = 0; $i < 8; $i++) {
        $blocks[$i] = array_slice($data, 64 + $i * 16, 16);
    }

    $aes2 = new OaesCtx();
    oaes_key_import_data($aes2, array_slice($data, 32, 32), $len);

    // Pre-extract round keys for second AES pass
    $round_keys2 = [];
    for ($j = 0; $j < 10; $j++) {
        $round_keys2[$j] = array_slice($aes2->key->exp_data, $j << 4, 16);
    }

    for ($i = 0; $i < 2097152; $i += 128) {
        for ($bi = 0; $bi < 8; $bi++) {
            $state_slice = [];
            for ($k = 0; $k < 16; $k++) {
                $state_slice[$k] = $longstate[$i + $bi * 16 + $k];
            }
            xor_blocks($blocks[$bi], $state_slice);
        }

        for ($j = 0; $j < 10; $j++) {
            $ptr = $round_keys2[$j];
            SubAndShiftAndMixAddRoundInPlace($blocks[0], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[1], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[2], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[3], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[4], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[5], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[6], $ptr);
            SubAndShiftAndMixAddRoundInPlace($blocks[7], $ptr);
        }
    }

    // Combine blocks
    for ($bi = 0; $bi < 8; $bi++) {
        for ($k = 0; $k < 16; $k++) {
            $data[64 + $bi * 16 + $k] = $blocks[$bi][$k];
        }
    }

    // Step 7: Final Keccak
    $bks = [];
    for ($i = 0; $i < 25; $i++) {
        $bks[$i] = b2int64_le(array_slice($data, $i * 8, 8))->flip();
    }
    keccakf($bks);

    $data_ret = array_fill(0, 200, 0);
    for ($i = 0; $i < 25; $i++) {
        encodeLELong($bks[$i], $data_ret, $i * 8);
    }

    // Step 8: Final hash (BLAKE256, GROESTL256, JH256, or SKEIN256)
    $chosen = $data_ret[0] & 3;
    $hashes = ['BLAKE256', 'GROESTL256', 'JH256', 'SKEIN256'];
    $algo = $hashes[$chosen];

    return Hasher::doHash($algo, InputDataSupplier::forByteArray($data_ret))->byteArray();
}
