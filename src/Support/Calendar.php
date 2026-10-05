<?php

declare(strict_types=1);

namespace App\Support;

use App\Service\ValidationException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

final class Calendar
{
    public const SLOTS = ['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner'];

    public function __construct(private DateTimeZone $timezone, private ?Closure $clock = null) {}

    public function today(): string
    {
        $now = $this->clock === null ? new DateTimeImmutable('now', $this->timezone) : ($this->clock)();
        return $now->setTimezone($this->timezone)->format('Y-m-d');
    }

    public function date(string $date): DateTimeImmutable
    {
        $parsed = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date || (int) $parsed->format('Y') < 1) {
            throw new ValidationException(['date' => 'Choose a valid date in YYYY-MM-DD format.']);
        }
        return $parsed;
    }

    public function week(?string $date = null): array
    {
        $day = $this->date($date === null || $date === '' ? $this->today() : $date);
        $monday = $day->modify('-' . ((int) $day->format('N') - 1) . ' days');
        $sunday = $monday->modify('+6 days');
        $this->date($monday->format('Y-m-d'));
        $this->date($sunday->format('Y-m-d'));
        $days = [];
        for ($offset = 0; $offset < 7; ++$offset) {
            $date = $monday->modify("+$offset days");
            $days[] = ['date' => $date->format('Y-m-d'), 'label' => $date->format('l j F'), 'today' => $date->format('Y-m-d') === $this->today()];
        }
        return [
            'start' => $monday->format('Y-m-d'), 'end' => $sunday->format('Y-m-d'),
            'label' => $monday->format('j M Y') . ' – ' . $sunday->format('j M Y'),
            'previous' => (int) $monday->modify('-7 days')->format('Y') >= 1 ? $monday->modify('-7 days')->format('Y-m-d') : null,
            'next' => (int) $sunday->modify('+7 days')->format('Y') <= 9999 ? $monday->modify('+7 days')->format('Y-m-d') : null,
            'days' => $days,
        ];
    }
}
