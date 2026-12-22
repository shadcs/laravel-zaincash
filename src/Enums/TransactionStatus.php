<?php

namespace Ferga\ZainCash\Enums;

enum TransactionStatus: string
{
    case Pending = 'pending';
    case Success = 'success';
    case Failed = 'failed';
    case Reversed = 'reversed';

    /**
     * Maps one of ZainCash's status words using the lists in
     * config('zaincash.statuses'). Words we don't know count as pending,
     * so nothing is ever marked paid by accident.
     *
     * @param  array{success?: list<string>, failed?: list<string>, reversed?: list<string>}  $words
     */
    public static function fromApi(?string $status, array $words): self
    {
        $status = strtoupper(trim((string) $status));
        $in = fn (string $group): bool => in_array($status, array_map('strtoupper', (array) ($words[$group] ?? [])), true);

        return match (true) {
            $status === '' => self::Pending,
            $in('success') => self::Success,
            $in('reversed') => self::Reversed,
            $in('failed') => self::Failed,
            default => self::Pending,
        };
    }
}
