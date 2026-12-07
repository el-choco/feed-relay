<?php

namespace ElChoco\FeedRelay;

class FlarumParser
{
    public static function forum(string $url): string
    {
        $url = rtrim(SafeUrl::normalize(trim($url)), '/');
        if (parse_url($url, PHP_URL_QUERY) !== null || preg_match('~/api(?:/discussions)?$~i', $url)) throw new RelayException('invalid_forum_url');
        return $url;
    }

    public static function endpoint(string $forum): string
    {
        return self::forum($forum).'/api/discussions?'.http_build_query(['sort' => '-createdAt', 'page' => ['limit' => 50], 'include' => 'user,firstPost']);
    }

    public function parse(string $json, string $forum): array
    {
        try { $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new RelayException('invalid_api'); }
        if (!is_array($data) || !is_array($data['data'] ?? null) || !array_is_list($data['data'])) throw new RelayException('invalid_api');
        $users = [];
        $posts = [];
        foreach (is_array($data['included'] ?? null) ? $data['included'] : [] as $included) {
            if (is_array($included) && ($included['type'] ?? '') === 'posts' && is_scalar($included['id'] ?? null)) {
                $posts[(string) $included['id']] = $included;
            }
            if (is_array($included) && ($included['type'] ?? '') === 'users' && is_scalar($included['id'] ?? null)) {
                $name = $included['attributes']['displayName'] ?? $included['attributes']['username'] ?? '';
                if (is_string($name)) $users[(string) $included['id']] = FeedParser::text($name, 200);
            }
        }
        $items = [];
        foreach ($data['data'] as $record) {
            if (!is_array($record) || ($record['type'] ?? '') !== 'discussions') throw new RelayException('invalid_api');
            $a = $record['attributes'] ?? [];
            $id = $record['id'] ?? null;
            if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1 || !is_array($a) || !is_string($a['title'] ?? null)) throw new RelayException('invalid_api');
            if (($a['isHidden'] ?? false) === true || ($a['isApproved'] ?? true) === false) continue;
            $title = FeedParser::text($a['title'], 80);
            if ($title === '') continue;
            $url = self::forum($forum).'/d/'.rawurlencode((string) $id);
            $date = 0;
            if (is_string($a['createdAt'] ?? null)) {
                try { $date = (new \DateTimeImmutable($a['createdAt']))->getTimestamp(); } catch (\Throwable) {}
            }
            $user = $record['relationships']['user']['data']['id'] ?? null;
            $firstPost = $record['relationships']['firstPost']['data']['id'] ?? null;
            $excerpt = '';
            $post = is_scalar($firstPost) ? ($posts[(string) $firstPost] ?? null) : null;
            if ($post && is_array($post['attributes'] ?? null)) {
                $attributes = $post['attributes'];
                $discussion = $post['relationships']['discussion']['data']['id'] ?? null;
                if (($attributes['isHidden'] ?? false) !== true && ($attributes['isApproved'] ?? true) !== false
                    && ($attributes['contentType'] ?? '') === 'comment' && (int) ($attributes['number'] ?? 0) === 1
                    && ($discussion === null || (is_scalar($discussion) && (string) $discussion === (string) $id))
                    && is_string($attributes['contentHtml'] ?? null)) {
                    $excerpt = FeedParser::text($attributes['contentHtml'], 3000);
                }
            }
            $key = hash('sha256', $url);
            $items[$key] = ['key' => $key, 'title' => mb_strlen($title) < 3 ? $title.' …' : $title, 'url' => $url,
                'excerpt' => $excerpt, 'author' => is_scalar($user) ? ($users[(string) $user] ?? '') : '', 'date' => $date];
            if (count($items) >= 50) break;
        }
        $items = array_values($items);
        usort($items, fn ($a, $b) => $b['date'] <=> $a['date']);
        return $items;
    }
}
