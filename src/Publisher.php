<?php

namespace ElChoco\FeedRelay;

use Flarum\Api\Client;
use Flarum\User\User;

class Publisher
{
    public function __construct(private readonly Client $client) {}

    public static function content(array $item, object $source): string
    {
        $excerpt = mb_substr($item['excerpt'], 0, (int) $source->excerpt_length, 'UTF-8');
        $excerpt = str_replace(['@', '[', ']'], ['＠', '［', '］'], $excerpt);
        $excerpt = preg_replace('/([\\\\`*_{}\[\]<>#!|~])/', '\\\\$1', $excerpt);
        $url = str_replace(['<', '>', '(', ')', '[', ']', '"', "'", '\\'], ['%3C', '%3E', '%28', '%29', '%5B', '%5D', '%22', '%27', '%5C'], $item['url']);
        return ($excerpt !== '' ? $excerpt."\n\n" : '').$source->title."\n\n[Original](<".$url.">)";
    }

    public function publish(object $source, array $item): int
    {
        $actor = User::find($source->actor_id);
        if (!$actor || $actor->isGuest() || !$actor->is_email_confirmed || ($actor->suspended_until && new \DateTimeImmutable((string) $actor->suspended_until) > new \DateTimeImmutable())) throw new RelayException('actor_invalid');
        $actor->assertCan('startDiscussion');
        $data = ['type' => 'discussions', 'attributes' => ['title' => mb_substr($item['title'], 0, 80), 'content' => self::content($item, $source)],
            'relationships' => ['tags' => ['data' => array_map(fn ($id) => ['type' => 'tags', 'id' => (string) $id], json_decode($source->tags, true, 16, JSON_THROW_ON_ERROR))]]];
        try {
            $response = $this->client->withActor($actor)->withoutErrorHandling()->withBody(['data' => $data])->post('/discussions');
            if ($response->getStatusCode() >= 400) throw new RelayException('publish_failed');
            $id = json_decode((string) $response->getBody(), true)['data']['id'] ?? null;
            if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) throw new RelayException('publish_failed');
            return (int) $id;
        } catch (\Flarum\User\Exception\PermissionDeniedException) { throw new RelayException('permission_denied'); }
        catch (RelayException $e) { throw $e; }
        catch (\Throwable) { throw new RelayException('publish_failed'); }
    }
}
