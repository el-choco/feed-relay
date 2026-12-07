<?php

namespace ElChoco\FeedRelay;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class AdminController implements RequestHandlerInterface
{
    public function __construct(private readonly SourceService $sources, private readonly Processor $processor) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();
        $headers = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];
        try {
            if ($request->getMethod() === 'POST') {
                $input = $request->getParsedBody();
                if (!is_array($input) || strlen(json_encode($input)) > 20000) throw new RelayException('invalid_config');
                $action = $input['action'] ?? '';
                if ($action === 'save') {
                    if (!is_array($input['source'] ?? null)) throw new RelayException('invalid_config');
                    $this->sources->save($input['source']);
                }
                elseif ($action === 'toggle') {
                    if (!is_bool($input['enabled'] ?? null)) throw new RelayException('invalid_config');
                    $this->sources->settings->set('el-choco-feed-relay.enabled', $input['enabled'] ? '1' : '0');
                } elseif ($action === 'preview') {
                    if (!is_string($input['url'] ?? null)) throw new RelayException('invalid_config');
                    if (!is_string($input['kind'] ?? 'feed')) throw new RelayException('invalid_config');
                    $length = $input['excerpt_length'] ?? 800;
                    if (!is_int($length)) throw new RelayException('invalid_config');
                    return new JsonResponse(['preview' => $this->processor->preview($input['url'], $input['kind'] ?? 'feed', $length)], 200, $headers);
                } elseif ($action === 'fetch' || $action === 'delete') {
                    if (!is_int($input['id'] ?? null) || $input['id'] < 1) throw new RelayException('invalid_config');
                    if ($action === 'delete') $this->sources->delete($input['id']);
                    else $this->processor->run($input['id']);
                } else throw new RelayException('invalid_config');
            }
            $db = $this->sources->db;
            $sources = $db->table('feed_relay_sources')->orderBy('id')->get()->map(function ($source) use ($db) {
                $source->tags = json_decode($source->tags, true);
                $source->enabled = (bool) $source->enabled;
                $source->publish_enabled = (bool) $source->publish_enabled;
                $source->export_enabled = (bool) $source->export_enabled;
                $snapshot = $db->table('feed_relay_snapshots')->where('source_id', $source->id)->first();
                $source->snapshot_at = $snapshot?->updated_at;
                $source->snapshot_count = $snapshot ? count(json_decode($snapshot->payload, true) ?? []) : 0;
                foreach (['id', 'actor_id', 'interval_minutes', 'batch_limit', 'excerpt_length'] as $key) $source->$key = (int) $source->$key;
                $source->pending = $db->table('feed_relay_items')->where('source_id', $source->id)->where('status', 'pending')->count();
                $source->published = $db->table('feed_relay_items')->where('source_id', $source->id)->where('status', 'published')->count();
                unset($source->lock_token);
                return $source;
            })->all();
            $actorIds = array_map(fn ($s) => $s->actor_id, $sources);
            $authors = $actorIds ? $db->table('users')->whereIn('id', $actorIds)->get(['id', 'username'])->all() : [];
            $recent = $db->table('feed_relay_items')->where('status', 'published')->orderByDesc('id')->limit(30)->get(['source_id', 'discussion_id', 'published_at'])->all();
            return new JsonResponse(['enabled' => $this->sources->enabled(), 'runner_at' => $this->sources->settings->get('el-choco-feed-relay.runner_at'),
                'sources' => $sources, 'authors' => $authors, 'tags' => $db->table('tags')->orderBy('name')->get(['id', 'name', 'parent_id'])->all(), 'recent' => $recent], 200, $headers);
        } catch (RelayException $e) { return new JsonResponse(['error' => $e->reason], $e->status, $headers); }
    }
}
