<?php

namespace ElChoco\FeedRelay;

class Processor
{
    public function __construct(private readonly SourceService $sources, private readonly Fetcher $fetcher, private readonly FeedParser $parser, private readonly Publisher $publisher, private readonly ?\Psr\Log\LoggerInterface $logger = null) {}

    public function preview(string $url, string $kind = 'feed', int $length = 800): array
    {
        if ($length < 0 || $length > 3000) throw new RelayException('invalid_config');
        return array_map(function ($item) use ($length) {
            $item['excerpt'] = mb_substr($item['excerpt'], 0, $length);
            return $item;
        }, array_slice($this->read($url, $kind), 0, 5));
    }

    private function read(string $url, string $kind): array
    {
        if (!in_array($kind, ['feed', 'flarum'], true)) throw new RelayException('invalid_config');
        $feed = $this->fetcher->fetch($kind === 'flarum' ? FlarumParser::endpoint($url) : SafeUrl::normalize($url));
        return $kind === 'flarum' ? (new FlarumParser())->parse($feed['body'], $url) : $this->parser->parse($feed['body'], $feed['url']);
    }

    public function due(): ?int
    {
        if (!$this->sources->enabled()) return null;
        $now = gmdate('Y-m-d H:i:s');
        $record = $this->sources->db->table('feed_relay_sources')->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<=', $now))
            ->orderBy('last_checked_at')->orderBy('id')->first();
        return $record ? $this->run((int) $record->id) : null;
    }

    public function run(int $id): int
    {
        if (!$this->sources->enabled()) throw new RelayException('disabled');
        $db = $this->sources->db;
        $now = gmdate('Y-m-d H:i:s');
        $token = bin2hex(random_bytes(20));
        $claimed = $db->table('feed_relay_sources')->where('id', $id)->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<=', $now))
            ->update(['locked_until' => gmdate('Y-m-d H:i:s', time() + 300), 'lock_token' => $token]);
        if (!$claimed) throw new RelayException('busy_or_paused', 409);
        $source = $this->sources->source($id);
        $published = 0;
        $result = 'ok';
        try {
            $items = $this->read($source->url, $source->kind);
            $db->transaction(function () use ($source, $items, $token, $now, $db): void {
                $this->assertLock($source->id, $token);
                $payload = json_encode(array_slice($items, 0, 50), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $previous = $db->table('feed_relay_snapshots')->where('source_id', $source->id)->first();
                if (!$previous || $previous->payload !== $payload) $db->table('feed_relay_snapshots')->updateOrInsert(['source_id' => $source->id], ['payload' => $payload, 'updated_at' => $now]);
            });
            if (!$source->publish_enabled) { $result = 'ready:'.min(count($items), 50); return 0; }
            $backlogFull = false;
            $db->transaction(function () use ($source, $items, $token, $now, $db, &$backlogFull): void {
                $this->assertLock($source->id, $token);
                $known = $db->table('feed_relay_items')->where('source_id', $source->id)->whereIn('item_key', array_column($items, 'key'))->pluck('item_key')->all();
                $newCount = count(array_diff(array_column($items, 'key'), $known));
                if ($db->table('feed_relay_items')->where('source_id', $source->id)->where('status', 'pending')->count() + $newCount > 2000) { $backlogFull = true; return; }
                foreach (array_reverse($items, true) as $index => $item) {
                    if ($source->kind === 'flarum' && $item['excerpt'] !== '') {
                        $pending = $db->table('feed_relay_items')->where('source_id', $source->id)->where('item_key', $item['key'])->where('status', 'pending')->first();
                        if ($pending && (json_decode($pending->payload, true)['excerpt'] ?? '') === '') {
                            $db->table('feed_relay_items')->where('id', $pending->id)->update(['payload' => json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                        }
                    }
                    $status = !$source->initialized_at && ($source->initial_mode === 'new' || $index >= $source->batch_limit) ? 'skipped' : 'pending';
                    $db->table('feed_relay_items')->insertOrIgnore(['source_id' => $source->id, 'item_key' => $item['key'],
                        'payload' => $status === 'skipped' ? '{}' : json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'status' => $status, 'created_at' => $now]);
                }
                if (!$source->initialized_at) $db->table('feed_relay_sources')->where('id', $source->id)->update(['initialized_at' => $now]);
            });
            $pending = $db->table('feed_relay_items')->where('source_id', $id)->where('status', 'pending')->orderBy('id')->limit($source->batch_limit)->get();
            foreach ($pending as $record) {
                $db->transaction(function () use ($source, $record, $token, &$published, $db): void {
                    $this->assertLock($source->id, $token);
                    $current = $db->table('feed_relay_items')->where('id', $record->id)->lockForUpdate()->first();
                    if ($current->status !== 'pending') return;
                    $discussion = $this->publisher->publish($source, json_decode($current->payload, true, 16, JSON_THROW_ON_ERROR));
                    $db->table('feed_relay_items')->where('id', $current->id)->update(['status' => 'published', 'discussion_id' => $discussion, 'published_at' => gmdate('Y-m-d H:i:s'), 'payload' => '{}']);
                    $published++;
                });
            }
            $result = $backlogFull ? 'backlog_full' : 'ok:'.$published;
            return $published;
        } catch (RelayException $error) { $result = $error->reason; throw $error; }
        catch (\Flarum\User\Exception\PermissionDeniedException) { $result = 'permission_denied'; throw new RelayException($result); }
        catch (\Throwable $e) { $result = 'internal_error'; $this->logger?->error('Feed Relay import failed.', ['source_id' => $id, 'exception' => $e]); throw new RelayException($result, 500); }
        finally {
            $pending = $db->table('feed_relay_items')->where('source_id', $id)->where('status', 'pending')->exists();
            $db->table('feed_relay_sources')->where('id', $id)->where('lock_token', $token)->update([
                'lock_token' => null, 'locked_until' => null, 'last_checked_at' => gmdate('Y-m-d H:i:s'),
                'next_check_at' => gmdate('Y-m-d H:i:s', time() + (($source->publish_enabled && $pending && (str_starts_with($result, 'ok:') || $result === 'backlog_full')) ? 60 : (int) $source->interval_minutes * 60)),
                'last_result' => $result, 'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    private function assertLock(int $id, string $token): void
    {
        $record = $this->sources->db->table('feed_relay_sources')->where('id', $id)->lockForUpdate()->first();
        if (!$record || $record->lock_token !== $token || $record->locked_until <= gmdate('Y-m-d H:i:s')) throw new RelayException('busy', 409);
        if (!$this->sources->enabled() || !$record->enabled) throw new RelayException('disabled');
    }
}
