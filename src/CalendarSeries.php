<?php
declare(strict_types=1);

final class CalendarSeries
{
    private const FORMATS = ['date' => 'Y-m-d', 'time' => 'Y-m-d\TH:i:s\Z'];
    private const SCOPES = ['single', 'future', 'series'];

    public function __construct(private PDO $db, private int $owner)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_series (
            user_id BIGINT NOT NULL, id CHAR(32) NOT NULL, definition TEXT NOT NULL,
            PRIMARY KEY (user_id, id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_series_exceptions (
            user_id BIGINT NOT NULL, series_id CHAR(32) NOT NULL, ordinal INTEGER NOT NULL, replacement TEXT,
            PRIMARY KEY (user_id, series_id, ordinal)
        )');
    }

    public function create(array $event, array $rule): void
    {
        $frequency = $rule['frequency'] ?? '';
        $zone = $rule['timezone'] ?? '';
        if (!in_array($frequency, ['daily', 'weekly', 'monthly'], true)
            || !is_string($zone) || !in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new FileManagerException('Regra de repetição ou fuso horário inválido.', 400);
        }
        $definition = ['event' => $event, 'frequency' => $frequency, 'zone' => $event['allDay'] ? 'UTC' : $zone,
            'count' => null, 'until' => null];
        $end = $rule['end'] ?? 'never';
        if ($end === 'count') {
            $count = $rule['count'] ?? null;
            if (!is_int($count) || $count < 1 || $count > 10000) {
                throw new FileManagerException('A repetição deve ter entre 1 e 10.000 ocorrências.', 400);
            }
            $definition['count'] = $count;
        } elseif ($end === 'until') {
            $until = $rule['until'] ?? '';
            $day = is_string($until) ? DateTimeImmutable::createFromFormat('!Y-m-d', $until, new DateTimeZone('UTC')) : false;
            if (!$day || $day->format('Y-m-d') !== $until) {
                throw new FileManagerException('Data final da repetição inválida.', 400);
            }
            $definition['until'] = $until;
        } elseif ($end !== 'never') {
            throw new FileManagerException('Escolha como encerrar a repetição.', 400);
        }
        $this->validateDefinition($definition);
        $this->insert($definition);
    }

    public function listing(string $from, string $to, string $first, string $last): array
    {
        $query = $this->db->prepare('SELECT id, definition FROM calendar_series WHERE user_id = ?');
        $query->execute([$this->owner]);
        $series = $query->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$series) return [];
        $query = $this->db->prepare('SELECT series_id, ordinal, replacement FROM calendar_series_exceptions WHERE user_id = ?');
        $query->execute([$this->owner]);
        $exceptions = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $exceptions[$row['series_id']][(int)$row['ordinal']] = $row['replacement'];
        }

        $events = [];
        foreach ($series as $id => $json) {
            $definition = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $overrides = $exceptions[$id] ?? [];
            $anchor = self::start($definition);
            $event = $definition['event'];
            $left = $event['allDay'] ? $first : $from;
            $right = $event['allDay'] ? $last : $to;
            $days = (int)ceil((strtotime($event['end']) - strtotime($event['start'])) / 86400) + 2;
            $earliest = (new DateTimeImmutable($left, $anchor->getTimezone()))->setTimezone($anchor->getTimezone())->modify("-$days days");
            $index = $this->firstIndex($definition['frequency'], $anchor, $earliest);
            for (; ($occurrence = self::occurrence($definition, $index)) !== null; $index++) {
                if ($occurrence['start'] >= $right) break;
                if (!array_key_exists($index, $overrides) && $occurrence['end'] > $left) {
                    $events[] = self::record($id, $index, $definition, $occurrence);
                }
            }
            foreach ($overrides as $ordinal => $replacement) {
                if ($replacement === null || self::occurrence($definition, $ordinal) === null) continue;
                $replacement = json_decode($replacement, true, 512, JSON_THROW_ON_ERROR);
                [$lower, $upper] = $replacement['allDay'] ? [$first, $last] : [$from, $to];
                if ($replacement['start'] < $upper && $replacement['end'] > $lower) {
                    $events[] = self::record($id, $ordinal, $definition, $replacement);
                }
            }
        }
        return $events;
    }

    public function change(string $id, int $ordinal, string $scope, ?array $event): void
    {
        if ($ordinal < 0 || $ordinal > 4000000 || !in_array($scope, self::SCOPES, true)) {
            throw new FileManagerException('Selecione o alcance da alteração na série.', 400);
        }
        $this->db->beginTransaction();
        try {
            $sql = 'SELECT definition FROM calendar_series WHERE user_id = ? AND id = ?';
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
            $query = $this->db->prepare($sql);
            $query->execute([$this->owner, $id]);
            $json = $query->fetchColumn();
            $definition = $json === false ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $occurrence = $definition === null ? null : self::occurrence($definition, $ordinal);
            if ($occurrence === null) throw new FileManagerException('Ocorrência não encontrada.', 404);

            $query = $this->db->prepare('SELECT replacement FROM calendar_series_exceptions WHERE user_id = ? AND series_id = ? AND ordinal = ?');
            $query->execute([$this->owner, $id, $ordinal]);
            $replacement = $query->fetchColumn();
            if ($replacement === null) throw new FileManagerException('Esta ocorrência foi excluída.', 404);
            $actual = $replacement === false ? $occurrence : json_decode($replacement, true, 512, JSON_THROW_ON_ERROR);

            if ($scope === 'single') {
                $this->db->prepare('REPLACE INTO calendar_series_exceptions (user_id, series_id, ordinal, replacement) VALUES (?, ?, ?, ?)')
                    ->execute([$this->owner, $id, $ordinal, $event === null ? null : self::encode($event)]);
            } elseif ($event === null && ($scope === 'series' || $ordinal === 0)) {
                $this->db->prepare('DELETE FROM calendar_series_exceptions WHERE user_id = ? AND series_id = ?')->execute([$this->owner, $id]);
                $this->db->prepare('DELETE FROM calendar_series WHERE user_id = ? AND id = ?')->execute([$this->owner, $id]);
            } else {
                if ($event !== null && $event['allDay'] !== $definition['event']['allDay']) {
                    throw new FileManagerException('Para mudar o tipo da série, crie outra série ou altere somente esta ocorrência.', 400);
                }
                if ($scope === 'future' && $ordinal > 0) {
                    $this->changeFuture($id, $ordinal, $definition, $event);
                } else {
                    $definition['event'] = $scope === 'future' ? $event : self::shiftToSeriesStart($definition, $actual, $event);
                    $this->validateDefinition($definition);
                    $this->update($id, $definition);
                    $this->db->prepare('DELETE FROM calendar_series_exceptions WHERE user_id = ? AND series_id = ? AND ordinal = ?')
                        ->execute([$this->owner, $id, $ordinal]);
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function changeFuture(string $id, int $ordinal, array $definition, ?array $event): void
    {
        $past = $definition;
        $past['count'] = $ordinal;
        $this->update($id, $past);
        if ($event === null) {
            $this->db->prepare('DELETE FROM calendar_series_exceptions WHERE user_id = ? AND series_id = ? AND ordinal >= ?')
                ->execute([$this->owner, $id, $ordinal]);
            return;
        }

        $definition['event'] = $event;
        if ($definition['count'] !== null) $definition['count'] -= $ordinal;
        $this->validateDefinition($definition);
        $newId = $this->insert($definition);
        $this->db->prepare('UPDATE calendar_series_exceptions SET series_id = ?, ordinal = ordinal - ?
            WHERE user_id = ? AND series_id = ? AND ordinal > ?')->execute([$newId, $ordinal, $this->owner, $id, $ordinal]);
        $this->db->prepare('DELETE FROM calendar_series_exceptions WHERE user_id = ? AND series_id = ? AND ordinal = ?')
            ->execute([$this->owner, $id, $ordinal]);
    }

    private function validateDefinition(array $definition): void
    {
        if (self::occurrence($definition, 0) === null) {
            throw new FileManagerException('A data final da repetição deve alcançar a primeira ocorrência.', 400);
        }
        $event = $definition['event'];
        if (strtotime($event['end']) - strtotime($event['start']) > 366 * 86400) {
            throw new FileManagerException('A duração de um evento recorrente deve ser de até 366 dias.', 400);
        }
    }

    private function insert(array $definition): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO calendar_series (user_id, id, definition) VALUES (?, ?, ?)')
            ->execute([$this->owner, $id, self::encode($definition)]);
        return $id;
    }

    private function update(string $id, array $definition): void
    {
        $this->db->prepare('UPDATE calendar_series SET definition = ? WHERE user_id = ? AND id = ?')
            ->execute([self::encode($definition), $this->owner, $id]);
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function record(string $id, int $ordinal, array $definition, array $event): array
    {
        return $event + ['id' => $id, 'agenda' => 'local', 'provider' => 'local', 'editable' => true,
            'series' => ['ordinal' => $ordinal, 'frequency' => $definition['frequency']]];
    }

    private static function start(array $definition): DateTimeImmutable
    {
        $zone = new DateTimeZone($definition['zone']);
        return (new DateTimeImmutable($definition['event']['start'], $zone))->setTimezone($zone);
    }

    private function firstIndex(string $frequency, DateTimeImmutable $anchor, DateTimeImmutable $left): int
    {
        $days = (int)$anchor->setTime(0, 0)->diff($left->setTime(0, 0))->format('%r%a');
        return match ($frequency) {
            'daily' => max(0, $days - 1),
            'weekly' => max(0, intdiv($days, 7) - 1),
            'monthly' => max(0, ((int)$left->format('Y') - (int)$anchor->format('Y')) * 12
                + (int)$left->format('n') - (int)$anchor->format('n') - 1),
        };
    }

    private static function occurrence(array $definition, int $index): ?array
    {
        if ($definition['count'] !== null && $index >= $definition['count']) return null;
        $anchor = self::start($definition);
        $date = match ($definition['frequency']) {
            'daily' => $anchor->modify("+$index days"),
            'weekly' => $anchor->modify("+$index weeks"),
            'monthly' => self::monthDate($anchor, $index),
        };
        if ((int)$date->format('Y') > 9999
            || ($definition['until'] !== null && $date->format('Y-m-d') > $definition['until'])) return null;

        $event = $definition['event'];
        $span = (int)$anchor->setTime(0, 0)->diff($date->setTime(0, 0))->format('%r%a');
        $end = (new DateTimeImmutable($event['end'], $anchor->getTimezone()))->setTimezone($anchor->getTimezone())
            ->modify("+$span days");
        // A skipped local hour may normalize one endpoint. Keep positive duration in that case.
        if ($end <= $date) {
            $end = $date->setTimestamp($date->getTimestamp() + strtotime($event['end']) - strtotime($event['start']));
        }
        $event['start'] = self::format($date, $event['allDay']);
        $event['end'] = self::format($end, $event['allDay']);
        return $event;
    }

    private static function monthDate(DateTimeImmutable $anchor, int $months): DateTimeImmutable
    {
        $month = $anchor->modify('first day of this month')->modify("+$months months");
        return $month->setDate((int)$month->format('Y'), (int)$month->format('n'),
            min((int)$anchor->format('j'), (int)$month->format('t')));
    }

    private static function format(DateTimeImmutable $date, bool $allDay): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format($allDay ? self::FORMATS['date'] : self::FORMATS['time']);
    }

    private static function shiftToSeriesStart(array $definition, array $actual, array $event): array
    {
        $zone = new DateTimeZone($definition['zone']);
        $utc = new DateTimeZone('UTC');
        // Compare wall-clock values so shifting the series across DST preserves the chosen local time.
        $wall = static function (string $value) use ($zone, $utc): int {
            $date = (new DateTimeImmutable($value, $zone))->setTimezone($zone);
            return (new DateTimeImmutable($date->format('Y-m-d H:i:s'), $utc))->getTimestamp();
        };
        $shift = $wall($event['start']) - $wall($actual['start']);
        $duration = $wall($event['end']) - $wall($event['start']);
        $start = $wall($definition['event']['start']) + $shift;
        $fromWall = static fn(int $timestamp): DateTimeImmutable => new DateTimeImmutable(gmdate('Y-m-d H:i:s', $timestamp), $zone);
        $newStart = $fromWall($start);
        $newEnd = $fromWall($start + $duration);
        if ($newEnd <= $newStart) {
            $newEnd = $newStart->setTimestamp($newStart->getTimestamp() + strtotime($event['end']) - strtotime($event['start']));
        }
        $event['start'] = self::format($newStart, $event['allDay']);
        $event['end'] = self::format($newEnd, $event['allDay']);
        return $event;
    }
}
