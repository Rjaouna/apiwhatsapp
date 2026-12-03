<?php

namespace App\Http;

use App\Dto\DateRange;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class DateFilters
{
    public function __construct(private string $timezone) {}

    public function range(Request $request, string $default = 'today'): ?DateRange
    {
        $zone = new \DateTimeZone($this->timezone);
        $today = new \DateTimeImmutable('today', $zone);
        $tomorrow = $today->modify('+1 day');
        $period = $request->query->getString('period', $default);

        return match ($period) {
            'all' => null,
            'today' => new DateRange($today, $tomorrow),
            'yesterday' => new DateRange($today->modify('-1 day'), $today),
            'week' => new DateRange($today->modify('-6 days'), $tomorrow),
            'monthrolling' => new DateRange($today->modify('-29 days'), $tomorrow),
            'month' => new DateRange($today->modify('first day of this month'), $tomorrow),
            'custom' => $this->custom($request, $zone),
            default => throw new UnprocessableEntityHttpException('Période inconnue.'),
        };
    }

    private function custom(Request $request, \DateTimeZone $zone): DateRange
    {
        $from = $this->date($request->query->getString('from'), $zone);
        $to = $this->date($request->query->getString('to'), $zone);
        if ($to < $from || $to > $from->modify('+365 days')) {
            throw new UnprocessableEntityHttpException('La période doit contenir entre 1 et 366 jours.');
        }

        return new DateRange($from, $to->modify('+1 day'));
    }

    private function date(string $value, \DateTimeZone $zone): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new UnprocessableEntityHttpException('Saisissez des dates valides.');
        }

        return $date;
    }
}

