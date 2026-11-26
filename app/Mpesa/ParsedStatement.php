<?php

declare(strict_types=1);

namespace App\Mpesa;

final readonly class ParsedStatement
{
    /**
     * @param  list<StatementRow>  $rows
     * @param  list<string>  $errors  one human-readable message per rejected line
     */
    public function __construct(public array $rows, public array $errors, public int $totalLines) {}
}
