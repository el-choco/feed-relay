<?php

namespace ElChoco\FeedRelay;

class RssRenderer
{
    public function render(object $source, object $snapshot, string $selfUrl): string
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('rss'));
        $root->setAttribute('version', '2.0');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:atom', 'http://www.w3.org/2005/Atom');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', 'http://purl.org/dc/elements/1.1/');
        $channel = $root->appendChild($doc->createElement('channel'));
        $field = function (\DOMElement $parent, string $name, string $value) use ($doc): \DOMElement {
            $element = $doc->createElement($name);
            $element->appendChild($doc->createTextNode(preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? ''));
            $parent->appendChild($element);
            return $element;
        };
        $field($channel, 'title', $source->title);
        $field($channel, 'link', $source->url);
        $field($channel, 'description', 'Latest entries from '.$source->title);
        $field($channel, 'generator', 'Feed Relay 0.1.0-beta.3');
        $field($channel, 'ttl', (string) $source->interval_minutes);
        $field($channel, 'lastBuildDate', gmdate(DATE_RSS, strtotime($snapshot->updated_at.' UTC')));
        $self = $doc->createElementNS('http://www.w3.org/2005/Atom', 'atom:link');
        foreach (['href' => $selfUrl, 'rel' => 'self', 'type' => 'application/rss+xml'] as $key => $value) $self->setAttribute($key, $value);
        $channel->appendChild($self);
        foreach (json_decode($snapshot->payload, true, 32, JSON_THROW_ON_ERROR) as $entry) {
            $item = $channel->appendChild($doc->createElement('item'));
            $field($item, 'title', $entry['title']);
            $field($item, 'link', $entry['url']);
            $guid = $field($item, 'guid', $selfUrl.'#'.$entry['key']);
            $guid->setAttribute('isPermaLink', 'false');
            if (($entry['date'] ?? 0) > 0) $field($item, 'pubDate', gmdate(DATE_RSS, $entry['date']));
            $excerpt = mb_substr($entry['excerpt'] ?? '', 0, (int) $source->excerpt_length);
            if ($excerpt !== '') $field($item, 'description', htmlspecialchars($excerpt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            if (($entry['author'] ?? '') !== '') {
                $author = $doc->createElementNS('http://purl.org/dc/elements/1.1/', 'dc:creator');
                $author->appendChild($doc->createTextNode(FeedParser::text($entry['author'], 200)));
                $item->appendChild($author);
            }
        }
        return $doc->saveXML();
    }
}
