<?php

require $argv[1] ?? throw new RuntimeException('Pass the Flarum 2 vendor/autoload.php path.');
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'ElChoco\\FeedRelay\\')) require dirname(__DIR__).'/src/'.substr($class, strlen('ElChoco\\FeedRelay\\')).'.php';
});

use ElChoco\FeedRelay\{AdminController, FeedParser, FlarumParser, Fetcher, Processor, Publisher, RelayException, RssController, RssRenderer, SafeUrl, SourceService};
use Flarum\Api\{Client, ClientMiddlewarePipe};
use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Access\Gate;
use Flarum\User\User;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Laminas\Diactoros\{ServerRequest};
use Laminas\Diactoros\Response\JsonResponse;

$checks = 0;
function check(bool $value, string $label): void {
    global $checks;
    if (!$value) throw new RuntimeException($label);
    $checks++;
}
function rejects(callable $fn, string $reason): void {
    try { $fn(); } catch (RelayException $e) { check($e->reason === $reason, 'Expected '.$reason.', got '.$e->reason); return; }
    throw new RuntimeException('Expected '.$reason);
}
function rss(array $ids): string {
    $out = '<rss version="2.0"><channel><title>News</title>';
    foreach ($ids as $id) $out .= '<item><title>Article '.$id.'</title><link>https://example.org/news/'.$id.'</link><guid>article-'.$id.'</guid><pubDate>'.gmdate(DATE_RSS, 1700000000 + $id * 60).'</pubDate><description><![CDATA[<p>A &amp; B <b>story</b>.</p><script>bad()</script>]]></description></item>';
    return $out.'</channel></rss>';
}
$parser = new FeedParser();
$items = $parser->parse(rss([1, 2]), 'https://example.org/feed');
check(count($items) === 2 && $items[0]['title'] === 'Article 2', 'RSS sorted newest first');
check($items[0]['excerpt'] === 'A & B story.', 'HTML summary stripped and scripts excluded');
$atom = '<feed xmlns="http://www.w3.org/2005/Atom" xml:base="https://example.org/blog/"><entry><id>urn:one</id><title>Atom &amp; Friends</title><link rel="self" href="entry.xml"/><link href="article"/><published>2026-12-06T12:00:00Z</published><summary type="xhtml"><div xmlns="http://www.w3.org/1999/xhtml"><p>First</p><p>Second</p></div></summary></entry></feed>';
$entry = $parser->parse($atom, 'https://example.org/feed')[0];
check($entry['url'] === 'https://example.org/blog/article' && $entry['excerpt'] === 'First Second', 'Atom namespace, alternate link, xml:base and XHTML');
$linked = $parser->parse('<rss><channel><item><title>Permalink</title><guid>https://example.org/article#section</guid></item></channel></rss>', 'https://example.org');
check($linked[0]['url'] === 'https://example.org/article#section', 'RSS permalink GUID fallback and article fragments');
rejects(fn () => $parser->parse('<!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss/>', 'https://example.org'), 'invalid_feed');
rejects(fn () => $parser->parse('<html>Not a feed</html>', 'https://example.org'), 'invalid_feed');
rejects(fn () => $parser->parse('<rss><channel>', 'https://example.org'), 'invalid_feed');
rejects(fn () => $parser->parse(str_repeat('x', 2097153), 'https://example.org'), 'feed_too_large');
rejects(fn () => $parser->parse('<rss><channel><item><title>Unsafe</title><link>javascript:alert(1)</link></item></channel></rss>', 'https://example.org'), 'no_usable_items');
check($parser->parse('<rss><channel/></rss>', 'https://example.org') === [], 'Valid empty feed');
rejects(fn () => $parser->parse(rss(range(1, 501)), 'https://example.org'), 'too_many_items');
foreach (['127.0.0.1', '10.0.0.2', '192.168.1.1', '169.254.169.254', '100.65.1.1', '0.0.0.0', '224.0.0.1', '198.18.0.1', '::1', '::ffff:127.0.0.1', 'fc00::1', 'fe80::1', '2001:db8::1', '2002:7f00:1::'] as $ip) check(!SafeUrl::publicIp($ip), 'Non-public IP rejected: '.$ip);
check(SafeUrl::publicIp('8.8.8.8'), 'Public IPv4 accepted');
check(SafeUrl::publicIp('2606:4700:4700::1111'), 'Public IPv6 accepted');
check(SafeUrl::normalize('HTTPS://example.org/feed') === 'https://example.org/feed', 'Scheme normalized before DNS pinning');
foreach (['file:///tmp/test', 'https://user:pass@example.org/feed', 'https://example.org:8080/feed', "https://example.org/\n"] as $url) rejects(fn () => SafeUrl::normalize($url), 'invalid_url');
rejects(fn () => (new SafeUrl())->resolve('http://127.0.0.1/feed'), 'unsafe_address');

$capsule = new Manager();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fr_']);
$capsule->setAsGlobal(); $capsule->bootEloquent();
$db = $capsule->getConnection(); $schema = $db->getSchemaBuilder();
$schema->create('users', function (Blueprint $t): void { $t->increments('id'); $t->string('username'); $t->boolean('is_email_confirmed')->default(true); $t->dateTime('suspended_until')->nullable(); });
$schema->create('tags', function (Blueprint $t): void { $t->increments('id'); $t->string('name'); $t->unsignedInteger('parent_id')->nullable(); });
$schema->create('groups', function (Blueprint $t): void { $t->increments('id'); });
$schema->create('group_user', function (Blueprint $t): void { $t->unsignedInteger('user_id'); $t->unsignedInteger('group_id'); });
$schema->create('discussions', function (Blueprint $t): void { $t->increments('id'); $t->string('title'); });
$migration = require dirname(__DIR__).'/migrations/2026_12_06_000000_create_feed_relay_tables.php';
$migration['up']($schema);
$db->table('feed_relay_sources')->insert(['title' => 'Legacy', 'url' => 'https://legacy.example/rss', 'actor_id' => 1, 'tags' => '[1]', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
$addition = require dirname(__DIR__).'/migrations/2026_12_06_010000_add_api_sources_and_rss_output.php';
$addition['up']($schema);
$legacy = $db->table('feed_relay_sources')->first();
check($legacy->kind === 'feed' && (bool) $legacy->publish_enabled && !(bool) $legacy->export_enabled, 'Upgrade preserves imports and does not expose existing sources publicly');
$db->table('feed_relay_sources')->delete();
check($schema->hasTable('feed_relay_sources') && $schema->hasTable('feed_relay_items'), 'Prefixed migrations');
$db->table('users')->insert([['id' => 1, 'username' => 'admin'], ['id' => 2, 'username' => 'reader']]);
$db->table('groups')->insert(['id' => 1]);
$db->table('group_user')->insert(['user_id' => 1, 'group_id' => 1]);
$db->table('tags')->insert([['id' => 1, 'name' => 'News', 'parent_id' => null], ['id' => 2, 'name' => 'Partner', 'parent_id' => 1]]);
$settings = new class implements SettingsRepositoryInterface {
    public array $data = [];
    public function all(): array { return $this->data; }
    public function get(string $key, mixed $default = null): mixed { return $this->data[$key] ?? $default; }
    public function set(string $key, mixed $value): void { $this->data[$key] = $value; }
    public function delete(string $keyLike): void { unset($this->data[$keyLike]); }
};
$sources = new SourceService($db, $settings);
$config = ['title' => 'Partner', 'url' => 'https://example.org/rss', 'actor_id' => 1, 'tags' => [2], 'enabled' => true, 'interval_minutes' => 60, 'batch_limit' => 2, 'excerpt_length' => 800, 'initial_mode' => 'new'];
$id = $sources->save($config);
check(json_decode($sources->source($id)->tags, true) === [2, 1], 'Parent tags added automatically');
foreach ([['actor_id', 999], ['tags', [999]], ['interval_minutes', 0], ['batch_limit', 99]] as [$key, $value]) {
    $bad = $config; $bad[$key] = $value;
    rejects(fn () => $sources->save($bad), $key === 'actor_id' ? 'actor_invalid' : ($key === 'tags' ? 'tag_invalid' : 'invalid_config'));
}
rejects(fn () => $sources->save($config), 'duplicate_source');
$fetcher = new class extends Fetcher {
    public string $xml;
    public string $json = '';
    public string $lastUrl = '';
    public bool $fail = false;
    public function __construct() { $this->xml = rss([1, 2]); }
    public function fetch(string $url): array { $this->lastUrl = $url; if ($this->fail) throw new RelayException('fetch_failed'); return ['body' => str_contains($url, '/api/discussions?') ? $this->json : $this->xml, 'url' => $url]; }
};
$publisher = new class($db) extends Publisher {
    public bool $fail = false;
    public function __construct(private $db) {}
    public function publish(object $source, array $item): int {
        $id = $this->db->table('discussions')->insertGetId(['title' => $item['title']]);
        if ($this->fail) throw new RelayException('publish_failed');
        return $id;
    }
};
$processor = new Processor($sources, $fetcher, $parser, $publisher);
rejects(fn () => $processor->run($id), 'disabled');
check(count($processor->preview($config['url'])) === 2 && $db->table('feed_relay_items')->count() === 0, 'Preview is read-only');
$settings->set('el-choco-feed-relay.enabled', '1');
check($processor->run($id) === 0, 'First-run baseline skips existing topics');
check($db->table('feed_relay_items')->where('status', 'skipped')->count() === 2, 'Baseline remembered');
$fetcher->xml = rss([1, 2, 3, 4, 5]);
check($processor->run($id) === 2, 'New topics imported with batch cap');
check($db->table('feed_relay_items')->where('status', 'pending')->count() === 1, 'Remaining topic retained in backlog');
check($processor->run($id) === 1 && $processor->run($id) === 0, 'Backlog drains without duplicates');
check($db->table('discussions')->count() === 3, 'Exactly three native publications');
check($db->table('discussions')->orderBy('id')->pluck('title')->all() === ['Article 3', 'Article 4', 'Article 5'], 'Pending topics published oldest first');
$db->table('discussions')->delete();
check($processor->run($id) === 0, 'Deleted discussions are not reimported');
$bad = $config + ['id' => $id]; $bad['url'] = 'https://example.org/other';
rejects(fn () => $sources->save($bad), 'url_locked');
$db->table('feed_relay_sources')->where('id', $id)->update(['lock_token' => 'other', 'locked_until' => gmdate('Y-m-d H:i:s', time() + 120)]);
rejects(fn () => $processor->run($id), 'busy_or_paused');
rejects(fn () => $sources->save($config + ['id' => $id]), 'busy');
rejects(fn () => $sources->delete($id), 'busy');
$db->table('feed_relay_sources')->where('id', $id)->update(['locked_until' => null, 'lock_token' => null]);
$latest = $config; $latest['url'] = 'https://example.org/atom'; $latest['initial_mode'] = 'latest';
$second = $sources->save($latest);
check($processor->run($second) === 2, 'First-run latest imports only newest batch');
check($db->table('feed_relay_items')->where('source_id', $second)->where('status', 'skipped')->count() === 3, 'Older initial topics stay skipped');
$fetcher->xml = rss([1, 2, 3, 4, 5, 6]); $publisher->fail = true;
$before = $db->table('discussions')->count();
rejects(fn () => $processor->run($second), 'publish_failed');
check($db->table('discussions')->count() === $before, 'Failed publication rolls back native discussion');
check($db->table('feed_relay_items')->where('source_id', $second)->where('status', 'pending')->count() === 1, 'Failed entry stays pending');
$publisher->fail = false;
check($processor->run($second) === 1, 'Failed entry can be retried without duplication');
$fetcher->fail = true;
rejects(fn () => $processor->run($second), 'fetch_failed');
check($sources->source($second)->last_result === 'fetch_failed' && $sources->source($second)->lock_token === null, 'Fetch error recorded and lock released');
$fetcher->fail = false;
$settings->set('el-choco-feed-relay.enabled', '0');
check($processor->due() === null, 'Global pause stops scheduled publishing');
$settings->set('el-choco-feed-relay.enabled', '1');
$db->table('feed_relay_sources')->update(['next_check_at' => gmdate('Y-m-d H:i:s', time() + 3600)]);
check($processor->due() === null, 'Scheduler respects next-check interval');

$container = new Container();
$capture = new class implements \Psr\Http\Server\MiddlewareInterface {
    public $request;
    public bool $reject = false;
    public function process($request, $handler): \Psr\Http\Message\ResponseInterface {
        $this->request = $request;
        return new JsonResponse(['data' => ['type' => 'discussions', 'id' => '42']], $this->reject ? 403 : 201);
    }
};
$container->instance('feed-relay.capture', $capture);
$gate = new class($container, []) extends Gate {
    public bool $allowed = true;
    public function allows(User $actor, string $ability, string|\Flarum\Database\AbstractModel|null $model): bool { return $this->allowed && (int) $actor->id === 1; }
};
User::setGate($gate);
$realPublisher = new Publisher(new Client(new ClientMiddlewarePipe($container, ['feed-relay.capture'])));
check($realPublisher->publish($sources->source($id), $entry) === 42, 'Actual Flarum 2 API client returns discussion ID');
check($capture->request->getUri()->getPath() === '/discussions', 'Native discussion endpoint');
check(RequestUtil::getActor($capture->request)->id == 1, 'Publishing author preserved');
$payload = $capture->request->getParsedBody()['data'];
check($payload['relationships']['tags']['data'][0]['id'] === '2', 'Native tag relationships passed');
$capture->reject = true;
rejects(fn () => $realPublisher->publish($sources->source($id), $entry), 'publish_failed');
$capture->reject = false;
$db->table('users')->where('id', 1)->update(['is_email_confirmed' => false]);
rejects(fn () => $realPublisher->publish($sources->source($id), $entry), 'actor_invalid');
$db->table('users')->where('id', 1)->update(['is_email_confirmed' => true]);
$body = Publisher::content(['url' => 'https://example.org/a_(b)', 'excerpt' => '@admin [url=x] **bold**'], $sources->source($id));
check(!str_contains($body, '@admin') && str_contains($body, '［url=x］') && str_contains($body, '%28b%29'), 'Mentions and formatter markup neutralized; link delimiters encoded');

$controller = new AdminController($sources, $processor);
$request = RequestUtil::withActor(new ServerRequest(), User::find(1))->withMethod('GET');
$response = $controller->handle($request);
check($response->getStatusCode() === 200 && count(json_decode((string) $response->getBody(), true)['sources']) === 2, 'Admin API returns saved sources');
check(!str_contains((string) $response->getBody(), 'lock_token'), 'Lock tokens are not exposed');
try { $controller->handle(RequestUtil::withActor(new ServerRequest(), User::find(2))); throw new RuntimeException('Non-admin accepted'); }
catch (\Flarum\User\Exception\PermissionDeniedException) { check(true, 'Admin API rejects non-admin'); }
check($controller->handle($request->withMethod('POST')->withParsedBody(['action' => 'save', 'source' => 'invalid']))->getStatusCode() === 422, 'Invalid request shape rejected');
$apiData = ['data' => [], 'included' => [['type' => 'users', 'id' => '7', 'attributes' => ['displayName' => 'Marcus & Co']]]];
foreach ([10, 11] as $n) $apiData['data'][] = ['type' => 'discussions', 'id' => (string) $n, 'attributes' => ['title' => 'API <b>Topic</b> & '.$n, 'createdAt' => '2026-12-06T12:'.($n + 10).':00Z'], 'relationships' => ['user' => ['data' => ['id' => '7', 'type' => 'users']]]];
foreach ($apiData['data'] as &$record) {
    $postId = (string) (1000 + (int) $record['id']);
    $record['relationships']['firstPost']['data'] = ['type' => 'posts', 'id' => $postId];
    $apiData['included'][] = ['type' => 'posts', 'id' => $postId, 'attributes' => ['number' => 1, 'contentType' => 'comment', 'contentHtml' => '<p>Öffentlicher Startbeitrag &amp; Text. '.str_repeat('Ä', 1400).'</p><script>doNotCopy()</script>'], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => $record['id']]]]];
}
unset($record);
$apiParser = new FlarumParser();
$parsed = $apiParser->parse(json_encode($apiData), 'https://external.example/community');
check(count($parsed) === 2 && $parsed[0]['title'] === 'API Topic & 11', 'Flarum API discussion titles cleaned and sorted');
check($parsed[0]['author'] === 'Marcus & Co' && $parsed[0]['url'] === 'https://external.example/community/d/11', 'API authors and subdirectory URLs');
check(str_starts_with($parsed[0]['excerpt'], 'Öffentlicher Startbeitrag & Text.') && !str_contains($parsed[0]['excerpt'], 'doNotCopy'), 'Public first-post HTML becomes a plain-text excerpt');
check(str_contains(urldecode(FlarumParser::endpoint('https://external.example')), 'include=user,firstPost'), 'API explicitly requests public first posts');
$excerptSource = clone $sources->source($id); $excerptSource->excerpt_length = 800;
$publishedExcerpt = explode("\n\n", Publisher::content($parsed[0], $excerptSource))[0];
check(mb_strlen($publishedExcerpt) === 800, 'Native discussion content respects 800 Unicode characters');
$excerptSource->excerpt_length = 0;
check(!str_contains(Publisher::content($parsed[0], $excerptSource), 'Öffentlicher Startbeitrag'), 'Zero excerpt setting remains link-only');
foreach (['hidden', 'unapproved', 'reply', 'different_discussion', 'missing_html'] as $case) {
    $restricted = $apiData;
    $position = array_search('1011', array_column($restricted['included'], 'id'));
    if ($case === 'hidden') $restricted['included'][$position]['attributes']['isHidden'] = true;
    if ($case === 'unapproved') $restricted['included'][$position]['attributes']['isApproved'] = false;
    if ($case === 'reply') $restricted['included'][$position]['attributes']['number'] = 2;
    if ($case === 'different_discussion') $restricted['included'][$position]['relationships']['discussion']['data']['id'] = '999';
    if ($case === 'missing_html') unset($restricted['included'][$position]['attributes']['contentHtml']);
    check($apiParser->parse(json_encode($restricted), 'https://external.example')[0]['excerpt'] === '', 'No excerpt from '.$case.' post');
}
$unrelated = $apiData; unset($unrelated['data'][1]['relationships']['firstPost']);
check($apiParser->parse(json_encode($unrelated), 'https://external.example')[0]['excerpt'] === '', 'No arbitrary included post is used as an excerpt');
$hiddenData = $apiData; $hiddenData['data'][0]['attributes']['isHidden'] = true;
check(count($apiParser->parse(json_encode($hiddenData), 'https://external.example')) === 1, 'Hidden API discussions excluded');
$hiddenData = $apiData; $hiddenData['data'][0]['attributes']['isApproved'] = false;
check(count($apiParser->parse(json_encode($hiddenData), 'https://external.example')) === 1, 'Unapproved API discussions excluded');
rejects(fn () => $apiParser->parse('<html>Login</html>', 'https://external.example'), 'invalid_api');
rejects(fn () => FlarumParser::forum('https://external.example/api/discussions'), 'invalid_forum_url');
rejects(fn () => FlarumParser::forum('https://external.example/?q=secret'), 'invalid_forum_url');
$fetcher->json = json_encode($apiData);
$apiConfig = ['title' => 'Forum & Friends', 'kind' => 'flarum', 'url' => 'https://external.example/community', 'publish_enabled' => false, 'export_enabled' => true, 'actor_id' => null, 'tags' => [], 'enabled' => true, 'interval_minutes' => 30, 'batch_limit' => 2, 'excerpt_length' => 800, 'initial_mode' => 'new'];
$apiId = $sources->save($apiConfig);
check(mb_strlen($processor->preview($apiConfig['url'], 'flarum', 100)[0]['excerpt']) === 100, 'API preview respects selected excerpt length');
check($processor->preview($apiConfig['url'], 'flarum', 0)[0]['excerpt'] === '', 'API preview respects zero excerpt length');
$before = $db->table('discussions')->count();
check($processor->run($apiId) === 0 && $db->table('discussions')->count() === $before, 'RSS-only API source creates no discussions and needs no author/tags');
check(str_contains($fetcher->lastUrl, '/community/api/discussions?') && str_contains($fetcher->lastUrl, 'createdAt'), 'Processor builds Flarum API endpoint automatically');
check(!$sources->source($apiId)->initialized_at && !$db->table('feed_relay_items')->where('source_id', $apiId)->exists(), 'RSS-only refresh does not establish a publication baseline');
$db->table('feed_relay_snapshots')->where('source_id', $apiId)->update(['updated_at' => '2026-01-01 00:00:00']);
$processor->run($apiId);
check($db->table('feed_relay_snapshots')->where('source_id', $apiId)->value('updated_at') === '2026-01-01 00:00:00', 'Identical API refresh keeps RSS snapshot timestamp stable');
$routes = new \Flarum\Http\RouteCollection();
$routes->get('/feed-relay/feeds/{id}.xml', 'el-choco.feed-relay.rss', RssController::class);
$urls = new class($routes) extends \Flarum\Http\UrlGenerator {
    public function __construct($routes) { $this->routes['forum'] = new \Flarum\Http\RouteCollectionUrlGenerator('https://own.example/forum', $routes); }
};
$rssController = new RssController($sources, new RssRenderer(), $urls);
$rssRequest = (new ServerRequest())->withQueryParams(['id' => (string) $apiId]);
$rssResponse = $rssController->handle($rssRequest);
check($rssResponse->getStatusCode() === 200 && str_starts_with($rssResponse->getHeaderLine('Content-Type'), 'application/rss+xml'), 'Generated RSS is accessible without authentication');
$rssDoc = new DOMDocument(); check($rssDoc->loadXML((string) $rssResponse->getBody()), 'Generated RSS is valid XML');
check($rssDoc->getElementsByTagName('item')->length === 2 && $rssDoc->getElementsByTagName('title')->item(0)->textContent === 'Forum & Friends', 'RSS channel metadata and entry count');
check($rssDoc->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'creator')->item(0)->textContent === 'Marcus & Co', 'RSS author is XML-safe');
check(mb_strlen(html_entity_decode($rssDoc->getElementsByTagName('item')->item(0)->getElementsByTagName('description')->item(0)->textContent, ENT_QUOTES, 'UTF-8')) === 800, 'Generated RSS also respects the 800-character setting');
$unsafeExcerpt = $parsed[0]; $unsafeExcerpt['excerpt'] = '<img src=x onerror=alert(1)> & code';
$escapedXml = (new RssRenderer())->render($sources->source($apiId), (object) ['payload' => json_encode([$unsafeExcerpt]), 'updated_at' => '2026-12-06 12:00:00'], 'https://own.example/rss.xml');
$escapedDoc = new DOMDocument(); $escapedDoc->loadXML($escapedXml);
check(str_starts_with($escapedDoc->getElementsByTagName('description')->item(1)->textContent, '&lt;img'), 'Literal HTML in excerpts stays inert in RSS description HTML');
check($rssDoc->getElementsByTagNameNS('http://www.w3.org/2005/Atom', 'link')->item(0)->getAttribute('href') === 'https://own.example/forum/feed-relay/feeds/'.$apiId.'.xml', 'RSS self-link uses configured forum subdirectory and named route');
check($rssController->handle($rssRequest->withHeader('If-None-Match', $rssResponse->getHeaderLine('ETag')))->getStatusCode() === 304, 'RSS conditional GET returns 304');
check($rssController->handle((new ServerRequest())->withQueryParams(['id' => '999999']))->getStatusCode() === 404, 'Unknown RSS source returns 404');
$routeContainer = new Container(); $routeContainer->instance(RssController::class, $rssController);
$routeFactory = new \Flarum\Http\RouteHandlerFactory($routeContainer);
$dispatchRoutes = new \Flarum\Http\RouteCollection();
$dispatchRoutes->get('/feed-relay/feeds/{id}.xml', 'el-choco.feed-relay.rss', $routeFactory->toController(RssController::class));
$pipe = new \Laminas\Stratigility\MiddlewarePipe();
$pipe->pipe(new \Flarum\Http\Middleware\ResolveRoute($dispatchRoutes));
$pipe->pipe(new \Flarum\Http\Middleware\ExecuteRoute());
$routed = $pipe->handle((new ServerRequest())->withMethod('GET')->withUri(new \Laminas\Diactoros\Uri('/feed-relay/feeds/'.$apiId.'.xml'))->withQueryParams(['id' => '999999']));
check($routed->getStatusCode() === 200 && str_contains((string) $routed->getBody(), 'Forum &amp; Friends'), 'Actual Flarum routing injects path ID and returns RSS, overriding query parameters');
$newApi = $apiConfig; $newApi['id'] = $apiId; $newApi['url'] = 'https://external.example/other';
rejects(fn () => $sources->save($newApi), 'url_locked');
$withUrls = new SourceService($db, $settings, $urls);
$loop = $apiConfig; $loop['url'] = 'https://own.example/forum'; $loop['publish_enabled'] = true; $loop['actor_id'] = 1; $loop['tags'] = [1];
rejects(fn () => $withUrls->save($loop), 'self_import');
$apiConfig += ['id' => $apiId]; $apiConfig['publish_enabled'] = true; $apiConfig['actor_id'] = 1; $apiConfig['tags'] = [1]; $apiConfig['export_enabled'] = false;
$sources->save($apiConfig);
check($rssController->handle($rssRequest)->getStatusCode() === 404, 'RSS output can be disabled independently');
check($processor->run($apiId) === 0, 'Enabling discussion imports after RSS-only mode respects initial skip setting');
$third = $apiData['data'][0]; $third['id'] = '12'; $third['attributes']['title'] = 'New API topic'; $third['attributes']['createdAt'] = '2026-12-06T13:00:00Z'; $apiData['data'][] = $third;
$fetcher->json = json_encode($apiData);
check($processor->run($apiId) === 1, 'New API topic becomes one real discussion when publishing is enabled');
$apiConfig['export_enabled'] = true; $sources->save($apiConfig);
check($rssController->handle($rssRequest)->getStatusCode() === 200, 'RSS export and native discussion publishing can coexist');
$beforePayload = $db->table('feed_relay_snapshots')->where('source_id', $apiId)->value('payload');
$fetcher->json = 'broken'; rejects(fn () => $processor->run($apiId), 'invalid_api');
check($db->table('feed_relay_snapshots')->where('source_id', $apiId)->value('payload') === $beforePayload, 'Failed API fetch preserves last working RSS snapshot');
$newPending = $apiData['data'][1]; $newPending['id'] = '13'; $newPending['attributes']['title'] = 'Pending legacy topic';
$newPending['relationships']['firstPost']['data']['id'] = '1013';
$apiData['data'][] = $newPending;
$apiData['included'][] = ['type' => 'posts', 'id' => '1013', 'attributes' => ['number' => 1, 'contentType' => 'comment', 'contentHtml' => '<p>Restored pending excerpt.</p>'], 'relationships' => ['discussion' => ['data' => ['id' => '13', 'type' => 'discussions']]]];
$fetcher->json = json_encode($apiData);
$pendingApi = $apiParser->parse($fetcher->json, $apiConfig['url']);
$pendingApi = array_values(array_filter($pendingApi, fn ($item) => str_ends_with($item['url'], '/13')))[0];
$pendingApi['excerpt'] = '';
$db->table('feed_relay_items')->insert(['source_id' => $apiId, 'item_key' => $pendingApi['key'], 'status' => 'pending', 'payload' => json_encode($pendingApi), 'created_at' => gmdate('Y-m-d H:i:s')]);
$publisher->fail = true;
rejects(fn () => $processor->run($apiId), 'publish_failed');
$hydrated = json_decode($db->table('feed_relay_items')->where('source_id', $apiId)->where('item_key', $pendingApi['key'])->value('payload'), true);
check($hydrated['excerpt'] === 'Restored pending excerpt.', 'Legacy pending imports receive missing first-post excerpts');
$publisher->fail = false;
check($processor->run($apiId) === 1 && $processor->run($apiId) === 0, 'Hydrated entry publishes once without reimporting published discussions');
$queued = [];
for ($n = 0; $n < 2000; $n++) $queued[] = ['source_id' => $id, 'item_key' => hash('sha256', 'queued-'.$n), 'payload' => json_encode($entry), 'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s')];
$db->transaction(function () use ($db, $queued): void { foreach (array_chunk($queued, 100) as $chunk) $db->table('feed_relay_items')->insert($chunk); });
check($processor->run($id) === 2, 'Full backlog still drains existing pending entries');
check($sources->source($id)->last_result === 'backlog_full', 'Full backlog visible in source status');
check($db->table('feed_relay_items')->where('source_id', $id)->where('status', 'pending')->count() === 1998, 'Full backlog does not ingest above cap');
check($db->table('feed_relay_items')->where('status', 'published')->where('payload', '<>', '{}')->count() === 0, 'Published summaries removed from duplicate ledger');
$sources->delete($second);
check($db->table('feed_relay_items')->where('source_id', $second)->count() === 0 && $db->table('discussions')->count() > 0, 'Removing a source keeps publications');
foreach (require dirname(__DIR__).'/extend.php' as $extender) check($extender instanceof \Flarum\Extend\ExtenderInterface, 'Valid Flarum extender');
$en = Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__).'/locale/en.yml');
$de = Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__).'/locale/de.yml');
check(array_keys($en['el-choco-feed-relay']['admin']) === array_keys($de['el-choco-feed-relay']['admin']), 'DE/EN setting translations match');
check(array_keys($en['el-choco-feed-relay']['admin']['errors']) === array_keys($de['el-choco-feed-relay']['admin']['errors']), 'DE/EN error translations match');
$less = new Less_Parser(['modifyVars' => ['body-bg' => '#fff', 'control-bg' => '#eee', 'muted-color' => '#777']]);
$less->parseFile(dirname(__DIR__).'/less/admin.less');
check(strlen($less->getCss()) > 1000, 'Admin LESS compiles');
echo $checks." checks passed with Flarum 2 dependencies and isolated SQLite.\n";
