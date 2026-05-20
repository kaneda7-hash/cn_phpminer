<?php
declare(strict_types=1);

/**
 * PHP 8 Optimized unsigned 64-bit integer operations.
 *
 * Key optimizations over original u64.php:
 * - Typed properties and parameters
 * - Final class (enables JIT inlining)
 * - Eliminated redundant masking
 * - Removed unused methods
 * - Static factory for object reuse
 *
 * Consoliidated from u64_opt.php + byteArraytoStr/hex2Bytes utility functions.
 */

final class U64 {

    public int $hi;
    public int $lo;

    private static ?U64 $pool = null;

    public function __construct(int $hi = 0, int $lo = 0) {
        $this->hi = $hi & 0xFFFFFFFF;
        $this->lo = $lo & 0xFFFFFFFF;
    }

    public static function create(int $hi = 0, int $lo = 0): self {
        return new self($hi, $lo);
    }

    public static function zero(): self {
        static $zero;
        return $zero ??= new self(0, 0);
    }

    public function xor(U64 $b): U64 {
        return new self($this->hi ^ $b->hi, $this->lo ^ $b->lo);
    }

    public function xorInPlace(U64 $b): void {
        $this->hi = ($this->hi ^ $b->hi) & 0xFFFFFFFF;
        $this->lo = ($this->lo ^ $b->lo) & 0xFFFFFFFF;
    }

    public function and(U64 $b): U64 {
        return new self($this->hi & $b->hi, $this->lo & $b->lo);
    }

    public function or(U64 $b): U64 {
        return new self($this->hi | $b->hi, $this->lo | $b->lo);
    }

    public function not(): U64 {
        return new self(~$this->hi, ~$this->lo);
    }

    public function plus(U64 $b): U64 {
        $l = $this->lo + $b->lo;
        $h = $this->hi + $b->hi;
        // Carry from low
        $c = ($l >> 32) & 1;
        return new self($h + $c, $l);
    }

    public function multiply(U64 $b): U64 {
        // Karatsuba-inspired 32-bit multiply
        $a48 = ($this->hi >> 16) & 0xFFFF;
        $a32 = $this->hi & 0xFFFF;
        $a16 = ($this->lo >> 16) & 0xFFFF;
        $a00 = $this->lo & 0xFFFF;

        $b48 = ($b->hi >> 16) & 0xFFFF;
        $b32 = $b->hi & 0xFFFF;
        $b16 = ($b->lo >> 16) & 0xFFFF;
        $b00 = $b->lo & 0xFFFF;

        $c00 = $a00 * $b00;
        $c16 = ($c00 >> 16) + $a16 * $b00;
        $c00 &= 0xFFFF;
        $c16 += $a00 * $b16;
        $c32 = ($c16 >> 16) + $a32 * $b00;
        $c16 &= 0xFFFF;
        $c32 += $a16 * $b16;
        $c48 = ($c32 >> 16) + $a48 * $b00;
        $c32 &= 0xFFFF;
        $c32 += $a00 * $b32;
        $c48 += $c32 >> 16;
        $c32 &= 0xFFFF;
        $c32 += $a32 * $b16 + $a16 * $b32 + $a00 * $b48;
        $c48 += $c32 >> 16;
        $c32 &= 0xFFFF;
        $c48 = (($c48 + $a48 * $b32 + $a32 * $b48) & 0xFFFF);

        return new self(($c48 << 16) | $c32, ($c16 << 16) | $c00);
    }

    public function shiftLeft(int $bits): U64 {
        $bits %= 64;
        $h = $this->hi & 0xFFFFFFFF;
        $l = $this->lo & 0xFFFFFFFF;
        if ($bits === 0) return clone $this;
        if ($bits === 32) return new self(0, $h);
        if ($bits > 32) return new self(0, ($h << ($bits - 32)) & 0xFFFFFFFF);
        $up = ($l >> (32 - $bits)) & 0xFFFFFFFF;
        return new self(($h << $bits | $up) & 0xFFFFFFFF, ($l << $bits) & 0xFFFFFFFF);
    }

    public function shiftRightUnsigned(int $bits): U64 {
        $bits %= 64;
        $h = $this->hi & 0xFFFFFFFF;
        $l = $this->lo & 0xFFFFFFFF;
        if ($bits === 0) return clone $this;
        if ($bits === 32) return new self(0, $h);
        if ($bits > 32) return new self(0, ($h >> ($bits - 32)) & 0xFFFFFFFF);
        $mask = (1 << $bits) - 1;
        return new self(($h >> $bits) & 0xFFFFFFFF, (($l >> $bits) | (($h & $mask) << (32 - $bits))) & 0xFFFFFFFF);
    }

    public function rotateLeft(int $bits): U64 {
        $bits %= 64;
        $h = $this->hi & 0xFFFFFFFF;
        $l = $this->lo & 0xFFFFFFFF;
        if ($bits === 0) return clone $this;
        if ($bits === 32) return new self($l, $h);
        if ($bits > 32) return (new self($l, $h))->rotateLeft($bits - 32);
        $mask = (1 << $bits) - 1;
        $new_lo = (($l << $bits) | (($h >> (32 - $bits)) & $mask)) & 0xFFFFFFFF;
        $new_hi = (($h << $bits) | (($l >> (32 - $bits)) & $mask)) & 0xFFFFFFFF;
        return new self($new_hi, $new_lo);
    }

    public function flip(): U64 {
        return new self($this->lo, $this->hi);
    }

    public function flipInPlace(): void {
        $t = $this->hi;
        $this->hi = $this->lo;
        $this->lo = $t;
    }

    public function isZero(): bool {
        return $this->hi === 0 && $this->lo === 0;
    }

    public function addOne(): void {
        if ($this->lo === 0xFFFFFFFF) {
            $this->lo = 0;
            $this->hi = ($this->hi + 1) & 0xFFFFFFFF;
        } else {
            $this->lo++;
        }
    }
}

function u64(int $h, int $l): U64 {
    return U64::create($h, $l);
}

function decodeLELong(array $buf, int $off): U64 {
    $l = ($buf[$off] | ($buf[$off + 1] << 8) | ($buf[$off + 2] << 16) | ($buf[$off + 3] << 24)) & 0xFFFFFFFF;
    $h = (($buf[$off + 4] << 0) | ($buf[$off + 5] << 8) | ($buf[$off + 6] << 16) | ($buf[$off + 7] << 24)) & 0xFFFFFFFF;
    return new U64($h, $l);
}

function encodeLELong(U64 $val, array &$buf, int $off): void {
    $buf[$off]     = ($val->lo) & 0xFF;
    $buf[$off + 1] = ($val->lo >> 8) & 0xFF;
    $buf[$off + 2] = ($val->lo >> 16) & 0xFF;
    $buf[$off + 3] = ($val->lo >> 24) & 0xFF;
    $buf[$off + 4] = ($val->hi) & 0xFF;
    $buf[$off + 5] = ($val->hi >> 8) & 0xFF;
    $buf[$off + 6] = ($val->hi >> 16) & 0xFF;
    $buf[$off + 7] = ($val->hi >> 24) & 0xFF;
}

function encodeBELong(U64 $val, array &$buf, int $off): void {
    $buf[$off]     = ($val->hi) & 0xFF;
    $buf[$off + 1] = ($val->hi >> 8) & 0xFF;
    $buf[$off + 2] = ($val->hi >> 16) & 0xFF;
    $buf[$off + 3] = ($val->hi >> 24) & 0xFF;
    $buf[$off + 4] = ($val->lo) & 0xFF;
    $buf[$off + 5] = ($val->lo >> 8) & 0xFF;
    $buf[$off + 6] = ($val->lo >> 16) & 0xFF;
    $buf[$off + 7] = ($val->lo >> 24) & 0xFF;
}

function bufferEncode64(array &$buffer, int $offset, U64 $u): void {
    $buffer[$offset]     = ($u->hi >> 24) & 0xFF;
    $buffer[$offset + 1] = ($u->hi >> 16) & 0xFF;
    $buffer[$offset + 2] = ($u->hi >> 8) & 0xFF;
    $buffer[$offset + 3] = ($u->hi) & 0xFF;
    $buffer[$offset + 4] = ($u->lo >> 24) & 0xFF;
    $buffer[$offset + 5] = ($u->lo >> 16) & 0xFF;
    $buffer[$offset + 6] = ($u->lo >> 8) & 0xFF;
    $buffer[$offset + 7] = ($u->lo) & 0xFF;
}

function b2int64(array $b): U64 {
    return new U64(
        ($b[0] << 24) | ($b[1] << 16) | ($b[2] << 8) | $b[3],
        ($b[4] << 24) | ($b[5] << 16) | ($b[6] << 8) | $b[7]
    );
}

function b2int64_offset(array &$b, int $of): U64 {
    return new U64(
        (($b[$of] << 24) | ($b[$of + 1] << 16) | ($b[$of + 2] << 8) | $b[$of + 3]) & 0xFFFFFFFF,
        (($b[$of + 4] << 24) | ($b[$of + 5] << 16) | ($b[$of + 6] << 8) | $b[$of + 7]) & 0xFFFFFFFF
    );
}

function b2int64_le(array $b): U64 {
    return new U64(
        ($b[0]) | ($b[1] << 8) | ($b[2] << 16) | ($b[3] << 24),
        ($b[4]) | ($b[5] << 8) | ($b[6] << 16) | ($b[7] << 24)
    );
}

function b32toint(array $x, int $offset = 0): int {
    return ($x[$offset] | ($x[$offset + 1] << 8) | ($x[$offset + 2] << 16) | ($x[$offset + 3] << 24));
}

function memcpy(array &$dst, int $dOff, array $src, int $sOff, int $len): void {
    for ($i = 0; $i < $len; ++$i) {
        $dst[$dOff + $i] = $src[$sOff + $i];
    }
}

// ============================================================================
// UTILITY FUNCTIONS (used by phpminer.php entry point)
// ============================================================================

/**
 * Convert byte array to binary string.
 */
function byteArraytoStr(array $b): string {
    $res = '';
    $len = count($b);
    for ($i = 0; $i < $len; $i++) {
        $res .= chr($b[$i]);
    }
    return $res;
}

/**
 * Convert hex string to byte array.
 */
function hex2Bytes(string $blob): array {
    return array_values(unpack('C*', hex2bin($blob)));
}
