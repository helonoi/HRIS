<?php

declare(strict_types=1);

namespace App\Modules\Core\ValueObjects;

use App\Modules\Core\Enums\RoundingRule;
use Brick\Math\BigDecimal;
use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use SensitiveParameter;

/**
 * Nominal uang dalam rupiah bulat, boleh negatif, selalu muat di kolom bigint.
 *
 * Parameter angka bertipe `mixed`, bukan `int` atau `string`, supaya float bisa ditolak. Dengan
 * tipe `int`, PHP mengubah float jadi int diam-diam bila file pemanggil tidak memakai strict_types.
 * Tipe yang diterima tertulis di PHPDoc dan diperiksa Larastan.
 *
 * Pesan exception sengaja tidak memuat nominal, karena gaji tidak boleh masuk log.
 */
final readonly class Rupiah implements JsonSerializable
{
    private const string INTEGER_PATTERN = '/^-?[0-9]+\z/';

    private const string DECIMAL_PATTERN = '/^-?[0-9]+(\.[0-9]+)?\z/';

    private function __construct(private int $value) {}

    /**
     * @param  int|string  $value  Bilangan bulat, misalnya 7500000 atau "-2500".
     */
    public static function of(#[SensitiveParameter] mixed $value): self
    {
        if (is_int($value)) {
            return new self($value);
        }

        return self::fromDecimal(self::parse(
            $value,
            self::INTEGER_PATTERN,
            'Nominal rupiah harus int atau string angka bulat tanpa pemisah ribuan dan desimal.',
        ));
    }

    public static function sum(self ...$items): self
    {
        $total = BigDecimal::zero();

        foreach ($items as $item) {
            $total = $total->plus($item->value);
        }

        return self::fromDecimal($total);
    }

    public function plus(self $other): self
    {
        return self::fromDecimal($this->toDecimal()->plus($other->value));
    }

    public function minus(self $other): self
    {
        return self::fromDecimal($this->toDecimal()->minus($other->value));
    }

    /**
     * @param  int  $multiplier
     */
    public function times(mixed $multiplier): self
    {
        return self::fromDecimal($this->toDecimal()->multipliedBy(self::integer($multiplier, 'Pengali')));
    }

    public function negated(): self
    {
        return self::fromDecimal($this->toDecimal()->negated());
    }

    public function abs(): self
    {
        return self::fromDecimal($this->toDecimal()->abs());
    }

    /**
     * Kali persen: "1.75" berarti 1,75%. Dibulatkan sekali, ke rupiah bulat.
     *
     * @param  string  $percent
     */
    public function percentage(mixed $percent, RoundingRule $rounding): self
    {
        return $this->multiplyAndRound(self::decimal($percent)->withPointMovedLeft(2), $rounding);
    }

    /**
     * Kali faktor desimal: "1.75" berarti 1,75 kali. Dibulatkan sekali, ke rupiah bulat.
     *
     * @param  string  $factor
     */
    public function multipliedByFactor(mixed $factor, RoundingRule $rounding): self
    {
        return $this->multiplyAndRound(self::decimal($factor), $rounding);
    }

    /**
     * Prorata: nominal x pembilang / penyebut. Dikali dulu baru dibagi, dibulatkan sekali saat membagi.
     *
     * @param  int  $numerator
     * @param  int  $denominator  Harus lebih dari nol.
     */
    public function prorate(mixed $numerator, mixed $denominator, RoundingRule $rounding): self
    {
        return self::fromDecimal(
            $this->toDecimal()
                ->multipliedBy(self::integer($numerator, 'Pembilang prorata'))
                ->dividedBy(self::positiveInteger($denominator, 'Penyebut prorata'), 0, $rounding->toBrick()),
        );
    }

    /**
     * Bulatkan ke kelipatan. Bila kelipatannya berasal dari regulasi, pemanggil mengambilnya dari
     * layanan parameter regulasi.
     *
     * @param  int  $multiple  Harus lebih dari nol.
     */
    public function roundToMultipleOf(mixed $multiple, RoundingRule $rounding): self
    {
        $multiple = self::positiveInteger($multiple, 'Kelipatan pembulatan');

        return self::fromDecimal(
            $this->toDecimal()->dividedBy($multiple, 0, $rounding->toBrick())->multipliedBy($multiple),
        );
    }

    /**
     * @return int -1, 0, atau 1.
     */
    public function compareTo(self $other): int
    {
        return $this->value <=> $other->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function isZero(): bool
    {
        return $this->value === 0;
    }

    public function isNegative(): bool
    {
        return $this->value < 0;
    }

    public function isPositive(): bool
    {
        return $this->value > 0;
    }

    public function toInt(): int
    {
        return $this->value;
    }

    /**
     * Format tampilan Indonesia: Rp7.500.000, -Rp2.500, Rp0.
     */
    public function format(): string
    {
        // Diolah sebagai string supaya tepat sampai batas bigint; number_format() bertipe float.
        $digits = ltrim((string) $this->value, '-');
        $grouped = strrev(implode('.', str_split(strrev($digits), 3)));

        return ($this->isNegative() ? '-Rp' : 'Rp').$grouped;
    }

    public function jsonSerialize(): int
    {
        return $this->value;
    }

    private function toDecimal(): BigDecimal
    {
        return BigDecimal::of($this->value);
    }

    private function multiplyAndRound(BigDecimal $factor, RoundingRule $rounding): self
    {
        return self::fromDecimal($this->toDecimal()->multipliedBy($factor)->toScale(0, $rounding->toBrick()));
    }

    /**
     * Satu-satunya jalan dari hasil hitungan ke Rupiah. Batas bigint diperiksa di sini, bukan lewat
     * BigDecimal::toInt(), karena pesan exception-nya memuat nominal.
     */
    private static function fromDecimal(BigDecimal $value): self
    {
        if ($value->isGreaterThan(PHP_INT_MAX) || $value->isLessThan(PHP_INT_MIN)) {
            throw new OverflowException('Nominal rupiah melewati batas bigint.');
        }

        return new self($value->toInt());
    }

    private static function decimal(mixed $value): BigDecimal
    {
        return self::parse($value, self::DECIMAL_PATTERN, 'Persen atau faktor harus string desimal bertitik, misalnya "1.75".');
    }

    private static function parse(#[SensitiveParameter] mixed $value, string $pattern, string $message): BigDecimal
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException($message);
        }

        return BigDecimal::of($value);
    }

    private static function integer(mixed $value, string $label): int
    {
        if (! is_int($value)) {
            throw new InvalidArgumentException("{$label} harus int.");
        }

        return $value;
    }

    private static function positiveInteger(mixed $value, string $label): int
    {
        $value = self::integer($value, $label);

        if ($value <= 0) {
            throw new InvalidArgumentException("{$label} harus lebih dari nol.");
        }

        return $value;
    }
}
