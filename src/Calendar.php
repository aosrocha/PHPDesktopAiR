<?php
declare(strict_types=1);

final class Calendar
{
    private CalendarAccounts $accounts;
    private CalendarSeries $series;
    private const COLORS = ['sky', 'mint', 'sand', 'rose', 'lavender', 'gray'];
    private const UTC = 'UTC';

    public function __construct(private PDO $db, private int $owner)
    {
        $this->accounts = new CalendarAccounts($db, $owner);
        $this->series = new CalendarSeries($db, $owner);
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_events (
            user_id BIGINT NOT NULL, id CHAR(32) NOT NULL, title VARCHAR(240) NOT NULL,
            description TEXT NOT NULL, location VARCHAR(240) NOT NULL, start_at VARCHAR(25) NOT NULL,
            end_at VARCHAR(25) NOT NULL, all_day INTEGER NOT NULL, PRIMARY KEY(user_id, id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_event_colors (
            user_id BIGINT NOT NULL, provider VARCHAR(16) NOT NULL, event_key CHAR(64) NOT NULL,
            color VARCHAR(12) NOT NULL, PRIMARY KEY (user_id, provider, event_key)
        )');
    }

    public function status(): array
    {
        return $this->accounts->status();
    }

    public function authorize(string $provider, string $operation, string $account): ?string
    {
        return $this->accounts->authorize($provider, $operation, $account);
    }

    private static function datetime(string $value, bool $allDay): string
    {
        $format = $allDay ? 'Y-m-d' : 'Y-m-d\TH:i:s\Z';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone(self::UTC));
        if (!$date || $date->format($format) !== $value || (int)substr($value, 0, 4) < 1) {
            throw new FileManagerException('Data ou horário inválido.', 400);
        }
        return $value;
    }

    public function listing(string $provider, array $range): array
    {
        $from = self::datetime((string)($range['from'] ?? ''), false);
        $to = self::datetime((string)($range['to'] ?? ''), false);
        $first = self::datetime((string)($range['first'] ?? ''), true);
        $last = self::datetime((string)($range['last'] ?? ''), true);
        if ($from >= $to || $first >= $last || strtotime($to) - strtotime($from) > 50 * 86400
            || strtotime($last) - strtotime($first) > 50 * 86400) {
            throw new FileManagerException('Período da agenda inválido.', 400);
        }
        if ($provider === 'local') {
            $query = $this->db->prepare('SELECT id, title, description, location, start_at, end_at, all_day FROM calendar_events WHERE user_id = ? AND
                ((all_day = 1 AND start_at < ? AND end_at > ?) OR (all_day = 0 AND start_at < ? AND end_at > ?))');
            $query->execute([$this->owner, $last, $first, $to, $from]);
            $events = array_map(static function (array $event): array {
                return array_diff_key($event, array_flip(['start_at', 'end_at', 'all_day'])) + [
                    'start' => $event['start_at'], 'end' => $event['end_at'], 'allDay' => (bool)$event['all_day'],
                    'provider' => 'local', 'editable' => true,
                ];
            }, $query->fetchAll(PDO::FETCH_ASSOC));
            return [...$this->withColors($provider, $events), ...$this->series->listing($from, $to, $first, $last)];
        }

        $target = $provider;
        [$provider, $path, $request, $legacy] = $this->accounts->target($target);
        $events = [];
        $google = $provider === 'google';
        // Widen the remote query around midnight to include all-day dates in other time zones.
        $start = gmdate('Y-m-d\TH:i:s\Z', strtotime($from) - 86400);
        $end = gmdate('Y-m-d\TH:i:s\Z', strtotime($to) + 86400);
        $params = $google
            ? ['timeMin' => $start, 'timeMax' => $end, 'singleEvents' => 'true', 'maxResults' => 250]
            : ['startDateTime' => $start, 'endDateTime' => $end, '$top' => 250,
                '$select' => 'id,subject,body,location,start,end,isAllDay,type,attendees,isOrganizer,isCancelled'];
        $next = $path . '/calendarView?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        for ($page = 0; $page < 20; $page++) {
            $result = $request($google ? $path . '/events?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : $next);
            foreach ($result[$google ? 'items' : 'value'] ?? [] as $record) {
                $event = self::normalize($provider, $record);
                if ($event === null) continue;
                [$left, $right] = $event['allDay'] ? [$first, $last] : [$from, $to];
                if ($event['start'] < $right && $event['end'] > $left) $events[] = $event;
            }
            if ($google) {
                $params['pageToken'] = $result['nextPageToken'] ?? '';
                if ($params['pageToken'] === '') return $this->withColors($provider, $events, $target, $legacy);
            } else {
                $next = $result['@odata.nextLink'] ?? '';
                if ($next === '') return $this->withColors($provider, $events, $target, $legacy);
                if (!CalendarAccounts::graphPage($next, $path . '/calendarView')) {
                    throw new FileManagerException('Paginação inesperada da agenda Outlook.', 502);
                }
            }
        }
        throw new FileManagerException('Há muitos eventos no período. Abra uma semana para consultar.', 502);
    }

    private function withColors(string $provider, array $events, string $target = '', bool $legacy = false): array
    {
        $colors = [];
        $keys = array_map(static fn(array $event): string => hash('sha256', $target . $event['id']), $events);
        $oldKeys = $legacy ? array_map(static fn(array $event): string => hash('sha256', $event['id']), $events) : [];
        foreach (array_chunk(array_unique([...$keys, ...$oldKeys]), 250) as $batch) {
            $parameters = implode(',', array_fill(0, count($batch), '?'));
            $query = $this->db->prepare('SELECT event_key, color FROM calendar_event_colors
                WHERE user_id = ? AND provider = ? AND event_key IN (' . $parameters . ')');
            $query->execute([$this->owner, $provider, ...$batch]);
            $colors += $query->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($events as $index => &$event) {
            $event['color'] = $colors[$keys[$index]] ?? $colors[$oldKeys[$index] ?? ''] ?? null;
            $event['agenda'] = $target === '' ? $provider : $target;
        }
        return $events;
    }

    private function storeColor(string $provider, string $id, ?string $color, bool $delete): void
    {
        $key = hash('sha256', $id);
        if ($delete) {
            $query = $this->db->prepare('DELETE FROM calendar_event_colors WHERE user_id = ? AND provider = ? AND event_key = ?');
            $query->execute([$this->owner, $provider, $key]);
        } elseif ($color !== null) {
            $query = $this->db->prepare('REPLACE INTO calendar_event_colors (user_id, provider, event_key, color) VALUES (?, ?, ?, ?)');
            $query->execute([$this->owner, $provider, $key, $color]);
        }
    }

    private static function normalize(string $provider, array $record): ?array
    {
        $google = $provider === 'google';
        if (!isset($record['id'], $record['start'], $record['end'])
            || ($record['status'] ?? '') === 'cancelled' || ($record['isCancelled'] ?? false)) return null;

        $allDay = $google ? isset($record['start']['date']) : (bool)($record['isAllDay'] ?? false);
        $start = $record['start'][$google && $allDay ? 'date' : 'dateTime'] ?? '';
        $end = $record['end'][$google && $allDay ? 'date' : 'dateTime'] ?? '';
        if ($start === '' || $end === '') return null;
        $body = $google ? ($record['description'] ?? '') : ($record['body']['content'] ?? '');
        $html = $google || strtolower($record['body']['contentType'] ?? '') === 'html';
        return [
            'provider' => $provider, 'id' => $record['id'], 'allDay' => $allDay,
            'title' => $record[$google ? 'summary' : 'subject'] ?? '(Sem título)',
            'description' => $html ? html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $body,
            'location' => ($google ? ($record['location'] ?? '') : ($record['location']['displayName'] ?? '')),
            'start' => $allDay ? substr($start, 0, 10) : gmdate('Y-m-d\TH:i:s\Z', strtotime($start . ($google ? '' : ' UTC'))),
            'end' => $allDay ? substr($end, 0, 10) : gmdate('Y-m-d\TH:i:s\Z', strtotime($end . ($google ? '' : ' UTC'))),
            'editable' => empty($record['attendees']) && ($google
                ? empty($record['recurringEventId']) && empty($record['recurrence'])
                    && ($record['organizer']['self'] ?? false) && ($record['eventType'] ?? 'default') === 'default'
                : ($record['type'] ?? '') === 'singleInstance' && ($record['isOrganizer'] ?? false)),
        ];
    }

    public function mutate(string $provider, array $data): void
    {
        $id = (string)($data['id'] ?? '');
        $operation = $data['operation'] ?? '';
        if (!in_array($operation, ['save', 'delete'], true) || ($operation === 'delete' && $id === '')
            || ($id !== '' && !preg_match($provider === 'local' ? '/^[a-f0-9]{32}$/D' : '/^[A-Za-z0-9_=+!-]{1,1024}$/D', $id))) {
            throw new FileManagerException('Operação de agenda inválida.', 400);
        }
        $delete = $operation === 'delete';
        $color = $data['color'] ?? null;
        if ($color !== null && !in_array($color, self::COLORS, true)) {
            throw new FileManagerException('Cor de fundo inválida.', 400);
        }
        if (!$delete) {
            $title = trim((string)($data['title'] ?? ''));
            $description = (string)($data['description'] ?? '');
            $location = (string)($data['location'] ?? '');
            $allDay = ($data['allDay'] ?? false) === true;
            $start = self::datetime((string)($data['start'] ?? ''), $allDay);
            $end = self::datetime((string)($data['end'] ?? ''), $allDay);
            if ($title === '' || strlen($title) > 240 || strlen($description) > 12000
                || strlen($location) > 240 || $end <= $start) {
                throw new FileManagerException('Confira o título, os limites dos campos e o período do evento.', 400);
            }
        }
        $rule = $data['recurrence'] ?? null;
        $occurrence = $data['occurrence'] ?? null;
        if ($provider !== 'local' && ($rule !== null || $occurrence !== null)) {
            throw new FileManagerException('A criação e a edição de séries estão disponíveis na Minha agenda.', 400);
        }
        if ($provider === 'local' && ($rule !== null || $occurrence !== null)) {
            $event = $delete ? null : compact('title', 'description', 'location', 'start', 'end', 'allDay', 'color');
            if ($rule !== null && $occurrence === null && $id === '' && is_array($rule) && !$delete) {
                $this->series->create($event, $rule);
            } elseif ($rule === null && $id !== '' && is_int($occurrence) && is_string($data['scope'] ?? null)) {
                $this->series->change($id, $occurrence, $data['scope'], $event);
            } else {
                throw new FileManagerException('Operação de repetição inválida.', 400);
            }
            return;
        }
        if ($provider === 'local') {
            if ($delete) {
                $this->db->prepare('DELETE FROM calendar_events WHERE user_id = ? AND id = ?')->execute([$this->owner, $id]);
            } elseif ($id === '') {
                $id = bin2hex(random_bytes(16));
                $this->db->prepare('INSERT INTO calendar_events (title, description, location, start_at, end_at, all_day, user_id, id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$title, $description, $location, $start, $end, (int)$allDay, $this->owner, $id]);
            } else {
                $this->db->prepare('UPDATE calendar_events SET title = ?, description = ?, location = ?, start_at = ?, end_at = ?, all_day = ?
                    WHERE user_id = ? AND id = ?')->execute([$title, $description, $location, $start, $end, (int)$allDay, $this->owner, $id]);
            }
            $this->storeColor($provider, $id, $color, $delete);
            return;
        }

        $target = $provider;
        [$provider, $path, $request] = $this->accounts->target($target);
        $google = $provider === 'google';
        $resource = $path . '/events' . ($id === '' ? '' : '/' . rawurlencode($id));
        if ($id !== '') {
            $current = self::normalize($provider, $request($resource));
            if (!($current['editable'] ?? false)) {
                throw new FileManagerException('Edite eventos recorrentes, convites ou eventos especiais na agenda de origem.', 403);
            }
        }
        if ($delete) {
            $request($resource, 'DELETE');
            $this->storeColor($provider, $target . $id, null, true);
            return;
        }
        if ($google) {
            $field = $allDay ? 'date' : 'dateTime';
            $payload = ['summary' => $title, 'description' => htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'location' => $location, 'start' => [$field => $start], 'end' => [$field => $end]];
        } else {
            $date = static fn(string $value): array => ['dateTime' => $allDay ? $value . 'T00:00:00' : substr($value, 0, -1),
                'timeZone' => self::UTC];
            $payload = ['subject' => $title, 'body' => ['contentType' => 'text', 'content' => $description],
                'location' => ['displayName' => $location], 'start' => $date($start), 'end' => $date($end),
                'isAllDay' => $allDay];
        }
        $saved = $request($resource, $id === '' ? 'POST' : 'PATCH', $payload);
        $savedId = $saved['id'] ?? $id;
        if (is_string($savedId) && $savedId !== '') {
            $this->storeColor($provider, $target . $savedId, $color, false);
        }
    }
}
