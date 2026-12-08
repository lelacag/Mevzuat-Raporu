<?php

function event_next_occurrence(string $event_date, ?string $recurrence, ?DateTimeImmutable $now = null): DateTimeImmutable {
    $start = new DateTimeImmutable($event_date);
    $now = $now ?? new DateTimeImmutable('now', $start->getTimezone());
    if ($start >= $now || !in_array($recurrence, ['weekly', 'monthly', 'yearly'], true)) {
        return $start;
    }

    if ($recurrence === 'weekly') {
        $days = (int)$start->setTime(0, 0)->diff($now->setTime(0, 0))->format('%a');
        $candidate = $start->modify('+' . (intdiv($days, 7) * 7) . ' days');
        return $candidate < $now ? $candidate->modify('+7 days') : $candidate;
    }

    $start_year = (int)$start->format('Y');
    $start_month = (int)$start->format('n');
    $day = (int)$start->format('j');
    $offset = $recurrence === 'monthly'
        ? max(0, ((int)$now->format('Y') - $start_year) * 12 + (int)$now->format('n') - $start_month)
        : max(0, (int)$now->format('Y') - $start_year);
    while (true) {
        $month_index = $start_month - 1 + ($recurrence === 'monthly' ? $offset : $offset * 12);
        $year = $start_year + intdiv($month_index, 12);
        $month = $month_index % 12 + 1;
        if (checkdate($month, $day, $year)) {
            $candidate = $start->setDate($year, $month, $day);
            if ($candidate >= $now) return $candidate;
        }
        $offset++;
    }
}