<?php

namespace ElChoco\FeedRelay;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;

class SourceService
{
    public function __construct(public readonly ConnectionInterface $db, public readonly SettingsRepositoryInterface $settings, private readonly ?\Flarum\Http\UrlGenerator $urls = null) {}

    public function enabled(): bool { return $this->settings->get('el-choco-feed-relay.enabled', '0') === '1'; }

    public function source(int $id): object
    {
        return $this->db->table('feed_relay_sources')->where('id', $id)->first() ?? throw new RelayException('not_found', 404);
    }

    public function save(array $input): int
    {
        $input += ['kind' => 'feed', 'publish_enabled' => true, 'export_enabled' => false];
        if (!in_array($input['kind'], ['feed', 'flarum'], true) || !is_bool($input['publish_enabled']) || !is_bool($input['export_enabled'])
            || (!$input['publish_enabled'] && !$input['export_enabled'])) throw new RelayException('invalid_config');
        if (!$input['publish_enabled'] && !is_int($input['actor_id'] ?? null)) $input['actor_id'] = 0;
        $id = $input['id'] ?? null;
        if ($id !== null && (!is_int($id) || $id < 1)) throw new RelayException('invalid_config');
        foreach (['title', 'url', 'initial_mode'] as $key) if (!is_string($input[$key] ?? null)) throw new RelayException('invalid_config');
        foreach (['actor_id' => [$input['publish_enabled'] ? 1 : 0, PHP_INT_MAX], 'interval_minutes' => [15, 10080], 'batch_limit' => [1, 5], 'excerpt_length' => [0, 3000]] as $key => [$min, $max]) {
            if (!is_int($input[$key] ?? null) || $input[$key] < $min || $input[$key] > $max) throw new RelayException('invalid_config');
        }
        if (trim($input['title']) === '' || mb_strlen($input['title']) > 120 || preg_match('/[\r\n]/', $input['title'])
            || !is_bool($input['enabled'] ?? null) || !in_array($input['initial_mode'], ['new', 'latest'], true)
            || !is_array($input['tags'] ?? null) || !array_is_list($input['tags']) || count($input['tags']) > 20 || ($input['publish_enabled'] && !$input['tags'])) throw new RelayException('invalid_config');
        $url = $input['kind'] === 'flarum' ? FlarumParser::forum($input['url']) : SafeUrl::normalize(trim($input['url']));
        if ($input['kind'] === 'flarum' && $input['publish_enabled'] && $this->urls) {
            $own = parse_url($this->urls->to('forum')->base());
            $other = parse_url($url);
            if (strcasecmp($own['host'] ?? '', $other['host'] ?? '') === 0 && rtrim($own['path'] ?? '', '/') === rtrim($other['path'] ?? '', '/')) throw new RelayException('self_import');
        }
        if ($input['publish_enabled'] && !$this->db->table('users')->where('id', $input['actor_id'])->exists()) throw new RelayException('actor_invalid');
        $tags = [];
        foreach ($input['tags'] as $tag) {
            if (!is_int($tag) || $tag < 1) throw new RelayException('invalid_config');
            $seen = [];
            do {
                if (isset($seen[$tag])) throw new RelayException('invalid_config');
                $seen[$tag] = true;
                $record = $this->db->table('tags')->where('id', $tag)->first();
                if (!$record) throw new RelayException('tag_invalid');
                $tags[$tag] = $tag;
                $tag = (int) $record->parent_id;
            } while ($tag);
        }
        return $this->db->transaction(function () use ($id, $input, $url, $tags): int {
            $now = gmdate('Y-m-d H:i:s');
            $old = $id ? $this->db->table('feed_relay_sources')->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && !$old) throw new RelayException('not_found', 404);
            if ($old && $old->locked_until && $old->locked_until > $now) throw new RelayException('busy', 409);
            if ($old && ($old->initialized_at || $this->db->table('feed_relay_snapshots')->where('source_id', $id)->exists())
                && ($url !== $old->url || $input['kind'] !== $old->kind)) throw new RelayException('url_locked');
            if (!$id && $this->db->table('feed_relay_sources')->count() >= 20) throw new RelayException('source_limit');
            $duplicate = $this->db->table('feed_relay_sources')->where('url', $url);
            if ($id) $duplicate->where('id', '<>', $id);
            if ($duplicate->exists()) throw new RelayException('duplicate_source');
            $values = array_intersect_key($input, array_flip(['actor_id', 'enabled', 'interval_minutes', 'batch_limit', 'excerpt_length', 'initial_mode', 'kind', 'publish_enabled', 'export_enabled']));
            $values += ['title' => trim($input['title']), 'url' => $url, 'tags' => json_encode(array_values($tags)), 'updated_at' => $now];
            if ($id) {
                $this->db->table('feed_relay_sources')->where('id', $id)->update($values);
                return $id;
            }
            return $this->db->table('feed_relay_sources')->insertGetId($values + ['created_at' => $now]);
        });
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $source = $this->db->table('feed_relay_sources')->where('id', $id)->lockForUpdate()->first();
            if (!$source) throw new RelayException('not_found', 404);
            if ($source->locked_until && $source->locked_until > gmdate('Y-m-d H:i:s')) throw new RelayException('busy', 409);
            $this->db->table('feed_relay_items')->where('source_id', $id)->delete();
            $this->db->table('feed_relay_snapshots')->where('source_id', $id)->delete();
            $this->db->table('feed_relay_sources')->where('id', $id)->delete();
        });
    }
}
