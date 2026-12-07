<?php

namespace ElChoco\FeedRelay;

use Flarum\Http\UrlGenerator;
use Laminas\Diactoros\Response\TextResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class RssController implements RequestHandlerInterface
{
    public function __construct(private readonly SourceService $sources, private readonly RssRenderer $renderer, private readonly UrlGenerator $urls) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getQueryParams()['id'] ?? null;
        if (!is_scalar($id) || !ctype_digit((string) $id)) return new TextResponse('Not found', 404, ['Cache-Control' => 'no-store']);
        $source = $this->sources->db->table('feed_relay_sources')->where('id', (int) $id)->first();
        if (!$source || !$source->export_enabled) return new TextResponse('Not found', 404, ['Cache-Control' => 'no-store']);
        $snapshot = $this->sources->db->table('feed_relay_snapshots')->where('source_id', $source->id)->first();
        if (!$snapshot) return new TextResponse('Feed not fetched yet', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '60']);
        $self = $this->urls->to('forum')->route('el-choco.feed-relay.rss', ['id' => $source->id]);
        $xml = $this->renderer->render($source, $snapshot, $self);
        $etag = '"'.hash('sha256', $xml).'"';
        $headers = ['Content-Type' => 'application/rss+xml; charset=utf-8', 'Cache-Control' => 'public, max-age=300', 'ETag' => $etag, 'X-Content-Type-Options' => 'nosniff'];
        if (trim($request->getHeaderLine('If-None-Match')) === $etag) return new TextResponse('', 304, $headers);
        return new TextResponse($xml, 200, $headers);
    }
}
