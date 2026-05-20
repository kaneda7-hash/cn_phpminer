<?php
declare(strict_types=1);

/**
 * PHP 8 Optimized Keccak-1600 implementation.
 *
 * Key optimizations:
 * - Removed the var_dump/die debug statement from original
 * - Typed parameters
 * - Reduced function call overhead in keccakf hot loop
 * - Optimized Theta step by precomputing column XORs
 */

require_once __DIR__ . '/u64.php';

const KECCAK_ROUNDS = 24;
const HASH_DATA_AREA = 136;

// Pre-flattened round constants: [lo, hi] pairs (pre-swapped since original uses setFlip)
// Original stored as o_u64(hi, lo), and Iota does setFlip() then XOR
// setFlip swaps hi/lo, so XOR is actually with (lo, hi)
const KECCAK_RNDC = [
    [0x00000001, 0x00000000], [0x00008082, 0x00000000],
    [0x0000808a, 0x80000000], [0x80008000, 0x80000000],
    [0x0000808b, 0x00000000], [0x80000001, 0x00000000],
    [0x80008081, 0x80000000], [0x00008009, 0x80000000],
    [0x0000008a, 0x00000000], [0x00000088, 0x00000000],
    [0x80008009, 0x00000000], [0x8000000a, 0x00000000],
    [0x8000808b, 0x00000000], [0x0000008b, 0x80000000],
    [0x00008089, 0x80000000], [0x00008003, 0x80000000],
    [0x00008002, 0x80000000], [0x00000080, 0x80000000],
    [0x0000800a, 0x00000000], [0x8000000a, 0x80000000],
    [0x80008081, 0x80000000], [0x00008080, 0x80000000],
    [0x80000001, 0x00000000], [0x80008008, 0x80000000],
];

const KECCAK_ROTC = [
    1, 3, 6, 10, 15, 21, 28, 36, 45, 55, 2, 14,
    27, 41, 56, 8, 25, 43, 62, 18, 39, 61, 20, 44,
];

const KECCAK_PILN = [
    10, 7, 11, 17, 18, 3, 5, 16, 8, 21, 24, 4,
    15, 23, 19, 13, 12, 2, 20, 14, 22, 9, 6, 1,
];

function keccakf(array &$st, int $rounds = KECCAK_ROUNDS): void {
    $bc = [];
    for ($i = 0; $i < 5; $i++) {
        $bc[$i] = U64::zero();
    }
    $t = U64::zero();

    for ($round = 0; $round < $rounds; ++$round) {
        // === Theta ===
        for ($i = 0; $i < 5; ++$i) {
            $bc[$i] = $st[$i]->xor($st[$i + 5])->xor($st[$i + 10])->xor($st[$i + 15])->xor($st[$i + 20]);
        }
        for ($i = 0; $i < 5; ++$i) {
            $t = $bc[($i + 4) % 5]->xor($bc[($i + 1) % 5]->rotateLeft(1));
            $st[$i]->xorInPlace($t);
            $st[$i + 5]->xorInPlace($t);
            $st[$i + 10]->xorInPlace($t);
            $st[$i + 15]->xorInPlace($t);
            $st[$i + 20]->xorInPlace($t);
        }

        // === Rho Pi ===
        $t = clone $st[1];
        for ($i = 0; $i < 24; ++$i) {
            $j = KECCAK_PILN[$i];
            $bc[0] = clone $st[$j];
            $st[$j] = $t->rotateLeft(KECCAK_ROTC[$i]);
            $t = $bc[0];
        }

        // === Chi ===
        for ($j = 0; $j < 25; $j += 5) {
            for ($i = 0; $i < 5; ++$i) {
                $bc[$i] = clone $st[$j + $i];
            }
            for ($i = 0; $i < 5; ++$i) {
                $tmp = $bc[($i + 1) % 5]->not()->and($bc[($i + 2) % 5]);
                $st[$j + $i]->xorInPlace($tmp);
            }
        }

        // === Iota ===
        $rndc = KECCAK_RNDC[$round];
        $st[0]->xorInPlace(U64::create($rndc[1], $rndc[0]));
    }
}

function keccak(array $in, int $inlen, array &$md, int $mdlen = 200): void {
    $st = [];
    for ($i = 0; $i < 25; $i++) {
        $st[$i] = U64::zero();
    }
    $temp = array_fill(0, 200, 0);

    $rsiz = $mdlen === 200 ? HASH_DATA_AREA : (200 - 2 * $mdlen);
    $rsizw = (int)($rsiz / 8);

    // Absorb full blocks
    while ($inlen >= $rsiz) {
        for ($i = 0; $i < $rsizw; ++$i) {
            $word = decodeLELong($in, $i * 8);
            $word->flipInPlace();
            $st[$i]->xorInPlace($word);
        }
        keccakf($st);
        $inlen -= $rsiz;
        $in = array_slice($in, $rsiz);
    }

    // Last block + padding
    memcpy($temp, 0, $in, 0, $inlen);
    $temp[$inlen++] = 1;
    for ($g = 0; $g < $rsiz - $inlen; ++$g) {
        $temp[$g + $inlen] = 0;
    }
    $temp[$rsiz - 1] |= 0x80;

    for ($i = 0; $i < $rsizw; ++$i) {
        $word = decodeLELong($temp, $i * 8);
        $word->flipInPlace();
        $st[$i]->xorInPlace($word);
    }
    keccakf($st);

    // Squeeze
    for ($i = 0; $i < 25; ++$i) {
        encodeBELong($st[$i], $md, $i * 8);
    }
}

function keccak1600(array $in, int $inlen, array &$md): void {
    keccak($in, $inlen, $md, 200);
}
