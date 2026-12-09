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
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_event_reminders (
            user_id BIGINT NOT NULL, event_id CHAR(32) NOT NULL, minutes_before INTEGER NOT NULL,
            PRIMARY KEY (user_id, event_id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_event_colors (
            user_id BIGINT NOT NULL, provider VARCHAR(16) NOT NULL, event_key CHAR(64) NOT NULL,
            color VARCHAR(12) NOT NULL, PRIMARY KEY (user_id, provider, event_key)
        )');
    }

    public function status(): array
    {
        $status=$this->accounts->status();
        $status['shared']=(new Contacts($this->db,$this->owner))->incoming();
        return $status;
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
        if (preg_match('/^shared:([1-9][0-9]{0,17})$/D',$provider,$match)) {
            $owner=(int)$match[1];
            $owners=array_map('intval',array_column((new Contacts($this->db,$this->owner))->incoming(),'id'));
            if (!in_array($owner,$owners,true)) throw new FileManagerException('Agenda compartilhada indisponível.',403);
            $events=(new self($this->db,$owner))->listing('local',$range);
            return array_map(static fn(array $event): array => array_replace($event,
                ['agenda'=>$provider,'editable'=>false,'reminder'=>-1]),$events);
        }
        $from = self::datetime((string)($range['from'] ?? ''), false);
        $to = self::datetime((string)($range['to'] ?? ''), false);
        $first = self::datetime((string)($range['first'] ?? ''), true);
        $last = self::datetime((string)($range['last'] ?? ''), true);
        if ($from >= $to || $first >= $last || strtotime($to) - strtotime($from) > 50 * 86400
            || strtotime($last) - strtotime($first) > 50 * 86400) {
            throw new FileManagerException('Período da agenda inválido.', 400);
        }
        if ($provider === 'local') {
            $query = $this->db->prepare('SELECT e.id, e.title, e.description, e.location, e.start_at, e.end_at, e.all_day, r.minutes_before
                FROM calendar_events e LEFT JOIN calendar_event_reminders r ON r.user_id = e.user_id AND r.event_id = e.id
                WHERE e.user_id = ? AND ((e.all_day = 1 AND e.start_at < ? AND e.end_at > ?)
                OR (e.all_day = 0 AND e.start_at < ? AND e.end_at > ?))');
            $query->execute([$this->owner, $last, $first, $to, $from]);
            $events = array_map(static function (array $event): array {
                return array_diff_key($event, array_flip(['start_at', 'end_at', 'all_day', 'minutes_before'])) + [
                    'start' => $event['start_at'], 'end' => $event['end_at'], 'allDay' => (bool)$event['all_day'],
                    'provider' => 'local', 'editable' => true,
                    'reminder' => $event['minutes_before'] === null ? -1 : (int)$event['minutes_before'],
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
                '$select' => 'id,subject,body,location,start,end,isAllDay,type,attendees,isOrganizer,isCancelled,seriesMasterId,isReminderOn,reminderMinutesBeforeStart'];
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
        $masterKeys = [];
        foreach ($events as $index => $event) {
            if (isset($event['series']['master'])) $masterKeys[$index] = hash('sha256', $target . $event['series']['master']);
        }
        foreach (array_chunk(array_unique([...$keys, ...$oldKeys, ...array_values($masterKeys)]), 250) as $batch) {
            $parameters = implode(',', array_fill(0, count($batch), '?'));
            $query = $this->db->prepare('SELECT event_key, color FROM calendar_event_colors
                WHERE user_id = ? AND provider = ? AND event_key IN (' . $parameters . ')');
            $query->execute([$this->owner, $provider, ...$batch]);
            $colors += $query->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($events as $index => &$event) {
            $event['color'] = $colors[$keys[$index]] ?? $colors[$oldKeys[$index] ?? ''] ?? $colors[$masterKeys[$index] ?? ''] ?? null;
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
        $master = $google ? ($record['recurringEventId'] ?? '') : ($record['seriesMasterId'] ?? '');
        $series = is_string($master) && self::remoteId($master) ? ['master' => $master] : null;
        return [
            'series' => $series, 'reminder' => self::remoteReminder($google, $record),
            'provider' => $provider, 'id' => $record['id'], 'allDay' => $allDay,
            'title' => $record[$google ? 'summary' : 'subject'] ?? '(Sem título)',
            'description' => $html ? html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $body,
            'location' => ($google ? ($record['location'] ?? '') : ($record['location']['displayName'] ?? '')),
            'start' => $allDay ? substr($start, 0, 10) : gmdate('Y-m-d\TH:i:s\Z', strtotime($start . ($google ? '' : ' UTC'))),
            'end' => $allDay ? substr($end, 0, 10) : gmdate('Y-m-d\TH:i:s\Z', strtotime($end . ($google ? '' : ' UTC'))),
            'editable' => empty($record['attendees']) && ($google
                ? empty($record['recurrence'])
                    && ($record['organizer']['self'] ?? false) && ($record['eventType'] ?? 'default') === 'default'
                : in_array($record['type'] ?? '', ['singleInstance', 'occurrence', 'exception'], true) && ($record['isOrganizer'] ?? false)),
        ];
    }

    private static function remoteReminder(bool $google, array $record): ?int
    {
        if (!$google) {
            if (!isset($record['isReminderOn'])) return null;
            return !$record['isReminderOn'] ? -1 : ($record['reminderMinutesBeforeStart'] ?? null);
        }
        if (!isset($record['reminders']) || ($record['reminders']['useDefault'] ?? false)) return null;
        $overrides = $record['reminders']['overrides'] ?? [];
        if (!$overrides) return -1;
        return count($overrides) === 1 && ($overrides[0]['method'] ?? '') === 'popup'
            ? ($overrides[0]['minutes'] ?? null) : null;
    }

    private function storeReminder(string $id, ?int $minutes, bool $delete): void
    {
        if ($delete || $minutes === -1) {
            $this->db->prepare('DELETE FROM calendar_event_reminders WHERE user_id = ? AND event_id = ?')
                ->execute([$this->owner, $id]);
        } elseif ($minutes !== null) {
            $this->db->prepare('REPLACE INTO calendar_event_reminders (user_id, event_id, minutes_before) VALUES (?, ?, ?)')
                ->execute([$this->owner, $id, $minutes]);
        }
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
        $reminder = $data['reminder'] ?? null;
        $maximum = $provider === 'local' ? 60 : 40320;
        if ($reminder !== null && (!is_int($reminder) || $reminder < -1 || $reminder > $maximum)) {
            throw new FileManagerException('Antecedência de lembrete inválida.', 400);
        }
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
        if ($provider === 'local' && ($rule !== null || $occurrence !== null)) {
            $event = $delete ? null : compact('title', 'description', 'location', 'start', 'end', 'allDay', 'color', 'reminder');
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
            $this->db->beginTransaction();
            try {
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
                $this->storeReminder($id, $reminder, $delete);
                $this->db->commit();
            } catch (Throwable $error) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $error;
            }
            return;
        }

        if ($occurrence !== null || ($rule !== null && (!is_array($rule) || $id !== '' || $delete))) {
            throw new FileManagerException('Operação de repetição inválida.', 400);
        }
        $target = $provider;
        [$provider, $path, $request] = $this->accounts->target($target);
        $google = $provider === 'google';
        $collection = $path . '/events';
        $resource = $collection . ($id === '' ? '' : '/' . rawurlencode($id));
        $event = $delete ? null : compact('title', 'description', 'location', 'start', 'end', 'allDay', 'color', 'reminder');
        $payload = $event === null ? null : self::remotePayload($google, $event);
        if ($event !== null && $reminder !== null) {
            $payload += $google
                ? ['reminders' => ['useDefault' => false, 'overrides' => $reminder < 0 ? [] : [['method' => 'popup', 'minutes' => $reminder]]]]
                : (['isReminderOn' => $reminder >= 0] + ($reminder >= 0 ? ['reminderMinutesBeforeStart' => $reminder] : []));
        }
        if ($rule !== null) $payload = array_replace($payload, CalendarRemoteSeries::schedule($google, $event, CalendarRemoteSeries::rule($rule)));
        if ($id !== '') {
            $record = $request($resource);
            $current = self::normalize($provider, $record);
            if (!($current['editable'] ?? false)) {
                throw new FileManagerException('Edite convites e eventos especiais na agenda de origem.', 403);
            }
            if ($current['series'] !== null) {
                $this->mutateRemoteSeries($provider, $target, $collection, $request, $record, $current,
                    $event, $payload, $data['scope'] ?? 'single');
                return;
            }
        }
        if ($delete) {
            $request($resource, 'DELETE');
            $this->storeColor($provider, $target . $id, null, true);
            return;
        }
        $saved = $request($resource, $id === '' ? 'POST' : 'PATCH', $payload);
        $this->saveRemoteColor($provider, $target, $saved['id'] ?? $id, $color);
    }

    private static function remoteId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_=+!-]{1,1024}$/D', $id) === 1;
    }

    private static function remotePayload(bool $google, array $event): array
    {
        $allDay = $event['allDay'];
        if ($google) {
            $field = $allDay ? 'date' : 'dateTime';
            return ['summary' => $event['title'],
                'description' => htmlspecialchars($event['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'location' => $event['location'], 'start' => [$field => $event['start']], 'end' => [$field => $event['end']]];
        }

        $date = static fn(string $value): array => ['dateTime' => $allDay ? $value . 'T00:00:00' : substr($value, 0, -1),
            'timeZone' => self::UTC];
        return ['subject' => $event['title'], 'body' => ['contentType' => 'text', 'content' => $event['description']],
            'location' => ['displayName' => $event['location']], 'start' => $date($event['start']), 'end' => $date($event['end']),
            'isAllDay' => $allDay];
    }

    private function saveRemoteColor(string $provider, string $target, mixed $id, ?string $color): void
    {
        if (is_string($id) && self::remoteId($id)) $this->storeColor($provider, $target . $id, $color, false);
    }

    private function mutateRemoteSeries(string $provider, string $target, string $collection, Closure $request,
        array $record, array $current, ?array $event, ?array $payload, mixed $scope): void
    {
        if (!in_array($scope, ['single', 'future', 'series'], true)) {
            throw new FileManagerException('Selecione o alcance da alteração.', 400);
        }
        $google = $provider === 'google';
        $masterId = $current['series']['master'];
        $masterPath = $collection . '/' . rawurlencode($masterId);
        $master = $request($masterPath);
        $base = self::normalize($provider, $master);
        $ownsMaster = $google ? ($master['organizer']['self'] ?? false) : ($master['isOrganizer'] ?? false);
        if ($base === null || !$ownsMaster || !empty($master['attendees']) || empty($master['recurrence'])) {
            throw new FileManagerException('O organizador deve alterar esta série na agenda de origem.', 403);
        }
        if ($scope === 'single') {
            $id = $current['id'];
            $request($collection . '/' . rawurlencode($id), $event === null ? 'DELETE' : 'PATCH', $payload);
            $this->storeColor($provider, $target . $id, $event['color'] ?? null, $event === null);
            return;
        }
        if ($event !== null && $event['allDay'] !== $base['allDay']) {
            throw new FileManagerException('Para mudar o tipo do evento, use a agenda de origem.', 400);
        }
        if ($scope === 'series') {
            if ($event === null) {
                $request($masterPath, 'DELETE');
                $this->storeColor($provider, $target . $masterId, null, true);
            } else {
                unset($payload['start'], $payload['end'], $payload['isAllDay']);
                if ($event['start'] !== $current['start'] || $event['end'] !== $current['end']) {
                    $payload += CalendarRemoteSeries::wholeTimes($google, $master, $base, $current, $event);
                }
                $request($masterPath, 'PATCH', $payload);
                $this->saveRemoteColor($provider, $target, $masterId, $event['color']);
            }
            return;
        }

        $original = CalendarRemoteSeries::originalDay($google, $record, $master);
        $first = $base['allDay'] ? $base['start'] === $original->format('Y-m-d')
            : strtotime($base['start']) === $original->getTimestamp();
        if ($event === null) {
            if ($first) {
                $request($masterPath, 'DELETE');
                $this->storeColor($provider, $target . $masterId, null, true);
            } else {
                $request($masterPath, 'PATCH', CalendarRemoteSeries::truncate($google, $master, $original, $base['allDay']));
            }
            return;
        }

        $rule = CalendarRemoteSeries::tailRule($google, $master, $original, $base['start']);
        $payload = array_replace($payload, CalendarRemoteSeries::schedule($google, $event, $rule));
        if ($first) {
            $request($masterPath, 'PATCH', $payload);
            $this->saveRemoteColor($provider, $target, $masterId, $event['color']);
            return;
        }
        if (!isset($payload['reminders']) && $google && isset($master['reminders'])) {
            $payload['reminders'] = $master['reminders'];
        } elseif (!$google && !isset($payload['isReminderOn']) && isset($master['isReminderOn'])) {
            $payload['isReminderOn'] = $master['isReminderOn'];
            if (isset($master['reminderMinutesBeforeStart'])) {
                $payload['reminderMinutesBeforeStart'] = $master['reminderMinutesBeforeStart'];
            }
        }
        $past = CalendarRemoteSeries::truncate($google, $master, $original, $base['allDay']);
        // Create the tail first so a failed create leaves the original series intact.
        // A deterministic provider key prevents duplicate tails when retrying the same split.
        $key = hash('sha256', json_encode([$target, $masterId, $original->format(DATE_ATOM), $payload], JSON_THROW_ON_ERROR));
        if ($google) {
            $payload['id'] = $key;
            try {
                $saved = $request($collection, 'POST', $payload);
            } catch (FileManagerException $error) {
                try {
                    $saved = $request($collection . '/' . $key);
                } catch (FileManagerException) {
                    throw $error;
                }
            }
        } else {
            $payload['transactionId'] = substr($key, 0, 8) . '-' . substr($key, 8, 4) . '-' . substr($key, 12, 4)
                . '-' . substr($key, 16, 4) . '-' . substr($key, 20, 12);
            $saved = $request($collection, 'POST', $payload);
        }
        if (!is_string($saved['id'] ?? null) || !self::remoteId($saved['id']) || ($saved['status'] ?? '') === 'cancelled'
            || ($saved['isCancelled'] ?? false)) {
            throw new FileManagerException('O serviço não confirmou a nova série. A série original foi mantida.', 502);
        }
        try {
            $request($masterPath, 'PATCH', $past);
        } catch (FileManagerException $error) {
            throw new FileManagerException('A série nova foi criada, mas o serviço não confirmou o encerramento da antiga. Tente novamente com os mesmos dados.', 502);
        }
        $this->saveRemoteColor($provider, $target, $saved['id'] ?? null, $event['color']);
    }
}
