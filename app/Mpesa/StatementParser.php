<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Support\Money;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Reads the documented CSV format (see docs/MPESA-CSV.md):
 *
 *   receipt,date,amount,phone,account_ref,payer_name
 *
 * Headers are matched case-insensitively. receipt, date and amount are
 * required; the other three columns may be empty or missing. Bad lines are
 * reported, never guessed at.
 */
final class StatementParser
{
    public const MAX_ROWS = 5_000;

    private const REQUIRED = ['receipt', 'date', 'amount'];

    private const DATE_FORMATS = ['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d', '!d/m/Y H:i:s', '!d/m/Y H:i', '!d/m/Y'];

    public function parse(string $csv): ParsedStatement
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new InvalidArgumentException('Could not read the file.');
        }
        fwrite($stream, $csv);
        rewind($stream);

        $header = fgetcsv($stream, escape: '');
        if ($header === false || $header === [null]) {
            throw new InvalidArgumentException('The file is empty.');
        }
        $columns = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
        $missing = array_diff(self::REQUIRED, $columns);
        if ($missing !== []) {
            throw new InvalidArgumentException('Missing column(s): '.implode(', ', $missing).'. Expected: receipt, date, amount, phone, account_ref, payer_name.');
        }

        $rows = [];
        $errors = [];
        $line = 1;
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map(fn ($c) => trim((string) $c), $cells)) === '') {
                continue; // blank line
            }
            if ($line - 1 > self::MAX_ROWS) {
                throw new InvalidArgumentException('Too many rows: import at most '.self::MAX_ROWS.' per file.');
            }

            $cells = array_pad($cells, count($columns), '');
            $row = array_combine($columns, array_slice($cells, 0, count($columns)));

            try {
                $rows[] = $this->row($line, $row);
            } catch (InvalidArgumentException $e) {
                $errors[] = "Line {$line}: {$e->getMessage()}";
            }
        }
        fclose($stream);

        return new ParsedStatement($rows, $errors, $line - 1);
    }

    /** @param array<string, string|null> $row */
    private function row(int $line, array $row): StatementRow
    {
        $receipt = strtoupper(trim((string) $row['receipt']));
        if (! preg_match('/^[A-Z0-9]{6,20}$/', $receipt)) {
            throw new InvalidArgumentException('receipt must be 6 to 20 letters or digits.');
        }

        $amount = Money::parse((string) $row['amount']);
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('amount must be more than zero.');
        }

        $phone = trim((string) ($row['phone'] ?? ''));

        return new StatementRow(
            $line,
            $receipt,
            $this->date(trim((string) $row['date'])),
            $amount,
            $phone === '' ? null : (Phone::normalise($phone) ?? $phone),
            $this->clean($row['account_ref'] ?? null, 60),
            $this->clean($row['payer_name'] ?? null, 120),
        );
    }

    private function date(string $value): CarbonImmutable
    {
        foreach (self::DATE_FORMATS as $format) {
            if (! CarbonImmutable::canBeCreatedFromFormat($value, $format)) {
                continue;
            }
            $date = CarbonImmutable::createFromFormat($format, $value);
            // Reject overflow such as 31/02/2026, which PHP would quietly turn into 3 March.
            if ($date->format(ltrim($format, '!')) === $value) {
                return $date;
            }
        }

        throw new InvalidArgumentException("date \"{$value}\" is not YYYY-MM-DD[ HH:MM[:SS]] or DD/MM/YYYY[ HH:MM[:SS]].");
    }

    private function clean(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
