<?php

namespace ElChoco\FeedRelay;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

class FeedParser
{
    public static function text(string $html, int $length = 3000): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            $doc->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($doc);
            foreach ($xpath->query('//script|//style|//iframe|//object') as $node) $node->parentNode->removeChild($node);
            foreach ($xpath->query('//p|//div|//br|//li|//h1|//h2|//h3') as $node) $node->appendChild($doc->createTextNode(' '));
            $text = preg_replace('/\s+/u', ' ', $doc->textContent) ?? '';
            return mb_substr(trim($text), 0, $length, 'UTF-8');
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    public function parse(string $xml, string $base): array
    {
        if (strlen($xml) > 2097152) throw new RelayException('feed_too_large');
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml)) throw new RelayException('invalid_feed');
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS) || $doc->doctype) throw new RelayException('invalid_feed');
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        $x = new DOMXPath($doc);
        $x->registerNamespace('a', 'http://www.w3.org/2005/Atom');
        $x->registerNamespace('c', 'http://purl.org/rss/1.0/modules/content/');
        $x->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        if ($doc->documentElement->localName === 'rss') $nodes = $x->query('/rss/channel/item');
        elseif ($doc->documentElement->namespaceURI === 'http://www.w3.org/2005/Atom' && $doc->documentElement->localName === 'feed') $nodes = $x->query('/a:feed/a:entry');
        else throw new RelayException('invalid_feed');
        if ($nodes->length > 500) throw new RelayException('too_many_items');
        $items = [];
        foreach ($nodes as $node) {
            $atom = $node->namespaceURI === 'http://www.w3.org/2005/Atom';
            $get = fn (string $path): string => trim($x->evaluate('string('.$path.')', $node));
            $title = self::text($get($atom ? 'a:title' : 'title'), 80);
            $url = $get($atom ? 'a:link[not(@rel) or @rel="alternate"]/@href' : 'link');
            if ($url === '' && !$atom && $get('guid/@isPermaLink') !== 'false') $url = $get('guid');
            if ($url === '' || $title === '') continue;
            $itemBase = $base;
            $parents = [];
            $baseNode = $atom ? ($x->query('a:link[not(@rel) or @rel="alternate"]', $node)->item(0) ?? $node) : $node;
            for ($parent = $baseNode; $parent instanceof DOMElement; $parent = $parent->parentNode) $parents[] = $parent;
            foreach (array_reverse($parents) as $parent) if ($parent->hasAttributeNS('http://www.w3.org/XML/1998/namespace', 'base')) {
                $itemBase = (string) UriResolver::resolve(new Uri($itemBase), new Uri($parent->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'base')));
            }
            try {
                $article = UriResolver::resolve(new Uri($itemBase), new Uri($url));
                $url = SafeUrl::normalize((string) $article->withFragment('')).($article->getFragment() !== '' ? '#'.$article->getFragment() : '');
            }
            catch (\Throwable) { continue; }
            $id = $get($atom ? 'a:id' : 'guid') ?: $url;
            $rawDate = $get($atom ? 'a:published' : 'pubDate') ?: $get($atom ? 'a:updated' : 'dc:date');
            try { $date = $rawDate !== '' ? (new \DateTimeImmutable($rawDate))->getTimestamp() : 0; }
            catch (\Throwable) { $date = 0; }
            $contentNode = $x->query($atom ? 'a:summary|a:content' : 'description|c:encoded', $node)->item(0);
            $content = '';
            if ($contentNode) foreach ($contentNode->childNodes as $child) $content .= $child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE ? $child->textContent : $doc->saveXML($child);
            $key = hash('sha256', $id);
            $items[$key] = ['key' => $key, 'title' => mb_strlen($title) < 3 ? $title.' …' : $title,
                'url' => $url, 'excerpt' => self::text($content), 'author' => self::text($get($atom ? 'a:author/a:name' : 'dc:creator') ?: $get($atom ? '/a:feed/a:author/a:name' : 'author'), 200), 'date' => $date];
        }
        if (!$items && $nodes->length > 0) throw new RelayException('no_usable_items');
        $items = array_values($items);
        usort($items, fn ($a, $b) => $b['date'] <=> $a['date']);
        return $items;
    }
}
