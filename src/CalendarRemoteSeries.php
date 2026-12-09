<?php
declare(strict_types=1);

final class CalendarRemoteSeries
{
    public static function rule(array $input): array
    {
        $frequency = $input['frequency'] ?? null;
        $zone = $input['timezone'] ?? null;
        $end = $input['end'] ?? null;
        if (!in_array($frequency, ['daily', 'weekly', 'monthly'], true)
            || !is_string($zone) || !in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || !in_array($end, ['count', 'until', 'never'], true)) {
            throw new FileManagerException('Regra de repetição inválida.', 400);
        }
        $count = $input['count'] ?? null;
        $until = $input['until'] ?? null;
        if ($end === 'count' && (!is_int($count) || $count < 1 || $count > 10000)) {
            throw new FileManagerException('Para agendas externas, informe entre 1 e 10.000 ocorrências.', 400);
        }
        if ($end === 'until' && (!is_string($until) || !self::validDate($until))) {
            throw new FileManagerException('Data final da repetição inválida.', 400);
        }
        return ['frequency' => $frequency, 'zone' => $zone, 'count' => $end === 'count' ? $count : null,
            'until' => $end === 'until' ? $until : null];
    }

    private static function validDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function timezone(string $zone): DateTimeZone
    {
        try {
            return new DateTimeZone($zone);
        } catch (Exception) {
            $iana = class_exists('IntlTimeZone') ? IntlTimeZone::getIDForWindowsID($zone) : false;
            if (is_string($iana) && $iana !== '') return new DateTimeZone($iana);
            throw new FileManagerException('O fuso desta série precisa ser tratado na agenda de origem.', 400);
        }
    }

    public static function schedule(bool $google, array $event, array $rule): array
    {
        $zone = $event['allDay'] ? 'UTC' : $rule['zone'];
        $timezone = self::timezone($zone);
        $start = (new DateTimeImmutable($event['start'], $timezone))->setTimezone($timezone);
        $end = (new DateTimeImmutable($event['end'], $timezone))->setTimezone($timezone);
        $startDay = $start->format('Y-m-d');
        $until = $rule['until'];
        $count = $rule['count'];
        $frequency = $rule['frequency'];
        if ($until !== null && $until < $startDay) {
            throw new FileManagerException('A repetição deve terminar na data inicial ou depois dela.', 400);
        }
        if ($google) {
            $repeat = 'RRULE:FREQ=' . strtoupper($frequency);
            if ($frequency === 'monthly') {
                $day = (int)$start->format('j');
                $repeat .= ';BYMONTHDAY=' . ($day > 28 ? implode(',', range(28, $day)) . ';BYSETPOS=-1' : $day);
            }
            if ($count !== null) $repeat .= ';COUNT=' . $count;
            if ($until !== null) {
                $cutoff = new DateTimeImmutable($until . ' 23:59:59', $timezone);
                $repeat .= ';UNTIL=' . ($event['allDay'] ? str_replace('-', '', $until)
                    : $cutoff->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z'));
            }
            $date = static fn(DateTimeImmutable $value): array => $event['allDay']
                ? ['date' => $value->format('Y-m-d')]
                : ['dateTime' => $value->format(DateTimeInterface::RFC3339), 'timeZone' => $zone];
            $recurrence = [$repeat];
        } else {
            $pattern = match ($frequency) {
                'daily' => ['type' => 'daily'],
                'weekly' => ['type' => 'weekly', 'daysOfWeek' => [strtolower($start->format('l'))], 'firstDayOfWeek' => 'monday'],
                'monthly' => ['type' => 'absoluteMonthly', 'dayOfMonth' => (int)$start->format('j')],
            };
            $range = ['startDate' => $startDay, 'recurrenceTimeZone' => $zone];
            $range += $count !== null ? ['type' => 'numbered', 'numberOfOccurrences' => $count]
                : ($until !== null ? ['type' => 'endDate', 'endDate' => $until] : ['type' => 'noEnd']);
            $recurrence = ['pattern' => $pattern + ['interval' => 1], 'range' => $range];
            $date = static fn(DateTimeImmutable $value): array =>
                ['dateTime' => $value->format('Y-m-d\TH:i:s'), 'timeZone' => $zone];
        }
        return ['start' => $date($start), 'end' => $date($end), 'recurrence' => $recurrence];
    }

    private static function googleParts(array $master): array
    {
        $rules = $master['recurrence'] ?? [];
        if (count($rules) !== 1 || !str_starts_with($rules[0] ?? '', 'RRULE:')) {
            throw new FileManagerException('Edite o intervalo desta série na agenda de origem.', 400);
        }
        $parts = [];
        foreach (explode(';', substr($rules[0], 6)) as $entry) {
            [$key, $value] = array_pad(explode('=', $entry, 2), 2, '');
            if ($value === '' || isset($parts[$key])) {
                throw new FileManagerException('Regra de repetição não reconhecida.', 400);
            }
            $parts[$key] = $value;
        }
        return $parts;
    }

    public static function originalDay(bool $google, array $instance, array $master): DateTimeImmutable
    {
        if ($google && isset($instance['originalStartTime']['date'])) {
            return new DateTimeImmutable($instance['originalStartTime']['date'], new DateTimeZone('UTC'));
        }
        $original = $google ? ($instance['originalStartTime']['dateTime'] ?? null) : ($instance['originalStart'] ?? null);
        if (!is_string($original) || $original === '') {
            throw new FileManagerException('O serviço não informou a data original da ocorrência.', 502);
        }
        $zone = $google ? ($master['start']['timeZone'] ?? 'UTC')
            : ($master['recurrence']['range']['recurrenceTimeZone'] ?? $master['originalStartTimeZone'] ?? 'UTC');
        return (new DateTimeImmutable($original))->setTimezone(self::timezone($zone));
    }

    public static function wholeTimes(bool $google, array $master, array $base, array $current, array $event): array
    {
        $zone = $google ? ($master['start']['timeZone'] ?? 'UTC')
            : ($master['recurrence']['range']['recurrenceTimeZone'] ?? $master['originalStartTimeZone'] ?? 'UTC');
        $timezone = self::timezone($zone);
        $at = static fn(string $value): DateTimeImmutable => (new DateTimeImmutable($value, $timezone))->setTimezone($timezone);
        $proposed = $at($event['start']);
        $proposedEnd = $at($event['end']);
        if ($event['allDay'] || $proposed->format('Y-m-d') !== $at($current['start'])->format('Y-m-d')) {
            throw new FileManagerException('Para mudar o dia da série inteira, use a agenda de origem ou escolha Este e os próximos.', 400);
        }
        $anchorDay = $at($base['start'])->format('Y-m-d');
        $days = (int)$proposed->setTime(0, 0)->diff($proposedEnd->setTime(0, 0))->format('%r%a');
        $first = new DateTimeImmutable($anchorDay . ' ' . $proposed->format('H:i:s'), $timezone);
        $lastDay = $first->modify("+$days days")->format('Y-m-d');
        $last = new DateTimeImmutable($lastDay . ' ' . $proposedEnd->format('H:i:s'), $timezone);
        if ($last <= $first) {
            throw new FileManagerException('O novo intervalo não é válido no fuso horário da série.', 400);
        }
        $format = $google ? DateTimeInterface::RFC3339 : 'Y-m-d\TH:i:s';
        return [
            'start' => ['dateTime' => $first->format($format), 'timeZone' => $zone],
            'end' => ['dateTime' => $last->format($format), 'timeZone' => $zone],
        ];
    }

    public static function truncate(bool $google, array $master, DateTimeImmutable $original, bool $allDay): array
    {
        if ($google) {
            $parts = self::googleParts($master);
            unset($parts['COUNT'], $parts['UNTIL']);
            $parts['UNTIL'] = $allDay ? $original->modify('-1 day')->format('Ymd')
                : $original->modify('-1 second')->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
            $rule = [];
            foreach ($parts as $key => $value) $rule[] = $key . '=' . $value;
            return ['recurrence' => ['RRULE:' . implode(';', $rule)]];
        }
        $recurrence = $master['recurrence'];
        unset($recurrence['range']['numberOfOccurrences']);
        $recurrence['range']['type'] = 'endDate';
        $recurrence['range']['endDate'] = $original->modify('-1 day')->format('Y-m-d');
        return ['recurrence' => $recurrence];
    }

    public static function tailRule(bool $google, array $master, DateTimeImmutable $original, string $start): array
    {
        $zone = $original->getTimezone();
        $initial = (new DateTimeImmutable($start, $zone))->setTimezone($zone);
        $days = (int)$initial->setTime(0, 0)->diff($original->setTime(0, 0))->format('%r%a');
        $months = ((int)$original->format('Y') - (int)$initial->format('Y')) * 12
            + (int)$original->format('n') - (int)$initial->format('n');
        if ($google) {
            $parts = self::googleParts($master);
            $frequency = strtolower($parts['FREQ'] ?? '');
            $count = isset($parts['COUNT']) ? (int)$parts['COUNT'] : null;
            $until = isset($parts['UNTIL']) ? (new DateTimeImmutable($parts['UNTIL'], $zone))->setTimezone($zone)->format('Y-m-d') : null;
            $monthDay = (int)$initial->format('j');
            $monthPattern = $monthDay > 28 ? implode(',', range(28, $monthDay)) : (string)$monthDay;
            $valid = !array_diff(array_keys($parts), ['FREQ', 'COUNT', 'UNTIL', 'INTERVAL', 'WKST', 'BYMONTHDAY', 'BYSETPOS'])
                && ($parts['INTERVAL'] ?? '1') === '1'
                && ($frequency === 'monthly'
                    ? ((!isset($parts['BYSETPOS']) && $monthDay <= 28 && ($parts['BYMONTHDAY'] ?? (string)$monthDay) === (string)$monthDay)
                        || (($parts['BYMONTHDAY'] ?? '') === $monthPattern && ($parts['BYSETPOS'] ?? '') === '-1'))
                    : !isset($parts['BYMONTHDAY']) && !isset($parts['BYSETPOS']));
        } else {
            $pattern = $master['recurrence']['pattern'] ?? [];
            $range = $master['recurrence']['range'] ?? [];
            $type = $pattern['type'] ?? '';
            $frequency = $type === 'absoluteMonthly' ? 'monthly' : $type;
            $count = ($range['type'] ?? '') === 'numbered' ? (int)$range['numberOfOccurrences'] : null;
            $until = ($range['type'] ?? '') === 'endDate' ? $range['endDate'] : null;
            $valid = ($pattern['interval'] ?? 0) === 1
                && ($type !== 'weekly' || ($pattern['daysOfWeek'] ?? []) === [strtolower($initial->format('l'))])
                && ($type !== 'absoluteMonthly' || ((int)$initial->format('j') <= 28 && ($pattern['dayOfMonth'] ?? 0) === (int)$initial->format('j')));
        }

        $before = match ($frequency) {
            'daily' => $days, 'weekly' => $days % 7 === 0 ? intdiv($days, 7) : -1,
            'monthly' => $months, default => -1,
        };
        if (!$valid || $before < 0 || ($count !== null && $count <= $before)) {
            throw new FileManagerException('Para dividir esta regra de repetição, use a agenda de origem.', 400);
        }
        return ['frequency' => $frequency, 'zone' => $zone->getName(),
            'count' => $count === null ? null : $count - $before, 'until' => $until];
    }
}
