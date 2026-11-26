<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An amount of Kenyan shillings held as an integer number of cents.
 *
 * Every monetary value in the app is a Money (or the raw integer cents behind
 * one). There is no float anywhere on the path: parsing is done on the decimal
 * string, and every division states its rounding rule.
 */
final readonly class Money implements JsonSerializable, Stringable
{
    private function __construct(public int $cents) {}

    public static function cents(int $cents): self
    {
        return new self($cents);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** Whole shillings, e.g. Money::kes(1500) is KES 1,500.00. */
    public static function kes(int $shillings): self
    {
        return new self(self::checked($shillings * 100));
    }

    /**
     * Parse a decimal string such as "1500", "1,500.5" or "KES 1,500.50".
     * More than two decimal places is an error, never silently rounded.
     */
    public static function parse(string $input): self
    {
        $clean = trim(str_ireplace(['KES', 'KSH', 'KSHS'], '', $input));
        $clean = str_replace([',', ' '], '', $clean);

        if (! preg_match('/^(-)?(\d+)(?:\.(\d{1,2}))?$/', $clean, $m)) {
            throw new InvalidArgumentException("Not a valid amount: \"{$input}\"");
        }

        $cents = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return new self($m[1] === '-' ? -$cents : $cents);
    }

    public function add(self $other): self
    {
        return new self(self::checked($this->cents + $other->cents));
    }

    public function sub(self $other): self
    {
        return new self(self::checked($this->cents - $other->cents));
    }

    public function times(int $factor): self
    {
        return new self(self::checked($this->cents * $factor));
    }

    public function negate(): self
    {
        return new self(-$this->cents);
    }

    /**
     * Apply a rate given in basis points (1 bp = 0.01%), rounding half away
     * from zero. 1 000 bps of KES 1,000 is KES 100.
     */
    public function bps(int $basisPoints): self
    {
        return new self(self::roundedDivide($this->cents * $basisPoints, 10_000));
    }

    /**
     * Split into $parts equal shares. Every share is the same except the last,
     * which absorbs the remainder, so the shares always add back to the total.
     *
     * @return list<self>
     */
    public function split(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidArgumentException('Cannot split into fewer than one part.');
        }

        $share = intdiv($this->cents, $parts);
        $shares = array_fill(0, $parts, new self($share));
        $shares[$parts - 1] = new self($this->cents - $share * ($parts - 1));

        return $shares;
    }

    /**
     * Divide in proportion to $ratios using the largest-remainder method.
     * The parts always add up to exactly this amount.
     *
     * @param  list<int>  $ratios
     * @return list<self>
     */
    public function allocate(array $ratios): array
    {
        $total = array_sum($ratios);
        if ($this->cents < 0) {
            throw new InvalidArgumentException('Only non-negative amounts can be allocated.');
        }
        if ($ratios === [] || $total <= 0 || min($ratios) < 0) {
            throw new InvalidArgumentException('Ratios must be non-negative and sum to more than zero.');
        }

        $parts = [];
        $remainders = [];
        $allocated = 0;
        foreach ($ratios as $i => $ratio) {
            $product = $this->cents * $ratio;
            $parts[$i] = intdiv($product, $total);
            $remainders[$i] = $product % $total;
            $allocated += $parts[$i];
        }

        $left = $this->cents - $allocated;
        arsort($remainders); // stable for equal remainders: earlier index wins
        foreach (array_keys($remainders) as $i) {
            if ($left <= 0) {
                break;
            }
            $parts[$i]++;
            $left--;
        }

        return array_map(static fn (int $c): self => new self($c), $parts);
    }

    /** Integer division with rounding half away from zero. */
    public static function roundedDivide(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        $sign = ($numerator < 0) === ($denominator < 0) ? 1 : -1;
        $n = abs($numerator);
        $d = abs($denominator);

        return $sign * intdiv(2 * $n + $d, 2 * $d);
    }

    public function isZero(): bool
    {
        return $this->cents === 0;
    }

    public function isPositive(): bool
    {
        return $this->cents > 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }

    public function greaterThan(self $other): bool
    {
        return $this->cents > $other->cents;
    }

    public function lessThan(self $other): bool
    {
        return $this->cents < $other->cents;
    }

    public function min(self $other): self
    {
        return $this->cents <= $other->cents ? $this : $other;
    }

    public function max(self $other): self
    {
        return $this->cents >= $other->cents ? $this : $other;
    }

    /** "KES 1,500.00", or "-KES 20.00" for negatives. */
    public function format(bool $withCurrency = true): string
    {
        $abs = abs($this->cents);
        $text = number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        $text = ($withCurrency ? 'KES ' : '').$text;

        return $this->cents < 0 ? '-'.$text : $text;
    }

    public function jsonSerialize(): int
    {
        return $this->cents;
    }

    public function __toString(): string
    {
        return $this->format();
    }

    private static function checked(int|float $value): int
    {
        if (! is_int($value)) {
            throw new \OverflowException('Money amount overflowed.');
        }

        return $value;
    }
}
