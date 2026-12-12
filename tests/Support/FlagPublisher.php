<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use PDO;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

/** Existing visibility flags are RPDE removal markers; source rows remain in one stable generation. */
final class FlagPublisher
{
    public const BASE = 'https://publisher.example/date';
    public const LICENSE = 'https://license.example/terms';
    private PDO $db;

    public function __construct(
        string $path,
        private ClockInterface $clock,
        private int $pageSize = 37,
        private string $epoch = 'a50fd936-2ac0-42e5-b01d-b790c5cfa631',
        private int $lagMicroseconds = 2000000,
    ) {
        $this->db = new PDO('sqlite:' . $path);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('CREATE TABLE event (id TEXT PRIMARY KEY, updated_us INTEGER NOT NULL,
            is_public INTEGER NOT NULL, caption TEXT NOT NULL)');
    }

    public function now(): int
    {
        $now = $this->clock->now();
        return (int) $now->format('U') * 1000000 + (int) $now->format('u');
    }

    public function put(string $id, int $modified, string $caption = 'Conference schedule'): void
    {
        $statement = $this->db->prepare('INSERT INTO event VALUES (?, ?, 1, ?)
            ON CONFLICT(id) DO UPDATE SET updated_us=excluded.updated_us,caption=excluded.caption,is_public=1');
        $statement->execute([$id, $modified, $caption]);
    }

    public function hardDelete(string $id): void
    {
        $statement = $this->db->prepare('DELETE FROM event WHERE id=?');
        $statement->execute([$id]);
    }

    public function hide(string $id, int $modified): void
    {
        $statement = $this->db->prepare('UPDATE event SET is_public=0, updated_us=? WHERE id=?');
        $statement->execute([$modified, $id]);
    }

    public function reset(string $epoch): void
    {
        $this->epoch = $epoch;
    }

    public function connection(): PDO
    {
        return $this->db;
    }

    /** Each descriptor or page is formed from one committed source snapshot. */
    public function response(string $uri): MockResponse
    {
        $this->db->beginTransaction();
        try {
            $eligibility = 'updated_us < ?';
            $parameters = [$this->now() - $this->lagMicroseconds];
            $epoch = $this->epoch;
            $feed = self::BASE . '/feeds/' . $epoch;
            $type = 'application/json';
            $status = 200;
            if (self::BASE . '/service' === $uri) {
                $type = 'application/ld+json';
                $body = ['@context' => 'https://momentful.io/date/context/0.0.1', 'type' => 'Service',
                    'id' => self::BASE, 'name' => 'Conference publisher', 'protocolVersion' => '0.0.1',
                    'roles' => ['publisher'], 'profiles' => ['https://momentful.io/date/profiles/core/0.0.1',
                        'https://momentful.io/date/profiles/rpde/0.0.1'],
                    'feeds' => [['id' => $feed, 'url' => $feed, 'epoch' => $epoch,
                        'profile' => 'https://momentful.io/date/profiles/rpde/0.0.1',
                        'minCursor' => 0, 'pollInterval' => 1]]];
            } elseif (explode('?', $uri, 2)[0] !== $feed) {
                $status = 410;
                $type = 'application/problem+json';
                $body = ['type' => 'https://momentful.io/date/problems/resync-required',
                    'status' => 410, 'descriptor' => self::BASE . '/service'];
            } else {
                $cursor = [];
                foreach (explode('&', (string) parse_url($uri, PHP_URL_QUERY)) as $pair) {
                    [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                    $cursor[rawurldecode($key)] = rawurldecode($value);
                }
                if (isset($cursor['afterTimestamp'], $cursor['afterId'])) {
                    $eligibility .= ' AND (updated_us > ? OR (updated_us = ? AND id > ? COLLATE BINARY))';
                    $parameters[] = (int) $cursor['afterTimestamp'];
                    $parameters[] = (int) $cursor['afterTimestamp'];
                    $parameters[] = substr($cursor['afterId'], strlen(self::BASE . '/publications/'));
                }
                $statement = $this->db->prepare('SELECT * FROM event WHERE ' . $eligibility
                    . ' ORDER BY updated_us,id COLLATE BINARY LIMIT ' . $this->pageSize);
                $statement->execute($parameters);
                $items = array_map($this->item(...), $statement->fetchAll(PDO::FETCH_ASSOC));
                $next = $uri;
                if ([] !== $items) {
                    $last = $items[array_key_last($items)];
                    $next = $feed . '?' . http_build_query(
                        ['afterTimestamp' => $last['modified'], 'afterId' => $last['id']],
                        '',
                        '&',
                        PHP_QUERY_RFC3986,
                    );
                }
                $body = ['license' => self::LICENSE, 'next' => $next, 'items' => $items];
            }
            $this->db->commit();
            return new MockResponse(
                json_encode($body, JSON_THROW_ON_ERROR),
                ['http_code' => $status, 'response_headers' => ['Content-Type: ' . $type]],
            );
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed> */
    private function item(array $row): array
    {
        $id = self::BASE . '/publications/' . $row['id'];
        $modified = (int) $row['updated_us'];
        if (0 === (int) $row['is_public']) {
            return ['id' => $id, 'kind' => 'date-publication', 'modified' => $modified, 'state' => 'deleted'];
        }
        $url = 'https://events.example/schedules/' . rawurlencode($row['id']);
        return ['id' => $id, 'kind' => 'date-publication', 'modified' => $modified, 'state' => 'updated',
            'data' => ['@context' => 'https://momentful.io/date/context/0.0.1', 'type' => 'Publication',
                'id' => $id, 'publisher' => self::BASE, 'revision' => $modified,
                'updated' => gmdate('Y-m-d\TH:i:s\Z', intdiv($modified, 1000000)), 'status' => 'active',
                'record' => ['structure' => 'collection', 'contentTypes' => ['https://schema.org/Collection'],
                    'name' => $row['caption'], 'url' => $url,
                    'representations' => [['href' => $url . '.ics', 'mediaType' => 'text/calendar',
                        'scope' => 'collection']]]]];
    }
}
