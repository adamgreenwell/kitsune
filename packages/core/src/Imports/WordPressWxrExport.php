<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use DOMCdataSection;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use InvalidArgumentException;
use XMLReader;

/**
 * Read the supported WXR fields from a private local snapshot.
 *
 * @internal
 *
 * @phpstan-type Term array{taxonomy: string, id: string, slug: string, title: string, parent: string, missing_definition?: true, parent_id?: string}
 * @phpstan-type Membership array{taxonomy: string, slug: string}
 * @phpstan-type Source array{sha256: string, blog: string, rows: list<SourceRow>, terms?: list<Term>, table_prefix?: string}
 * @phpstan-type SourceRow array{id: string, type: string, status: string, parent: string, slug: string, title: string, utc: ?string, content_sha256: string, excerpt_sha256?: string, comment_count?: string, has_author?: true, password_protected?: true, body?: string, body_finding?: string, permalink?: string, has_taxonomy_links?: true, memberships?: list<Membership>, unresolved_taxonomy_membership?: true, meta: array<string, list<?string>>}
 */
final class WordPressWxrExport
{
    private const WP = ['https://wordpress.org/export/1.2/', 'http://wordpress.org/export/1.2/'];

    private const FIELDS = [
        'id' => 'wp:post_id', 'type' => 'wp:post_type', 'status' => 'wp:status',
        'parent' => 'wp:post_parent', 'slug' => 'wp:post_name', 'title' => 'title',
        'utc' => 'wp:post_date_gmt', 'content' => 'content:encoded',
    ];

    /**
     * @param  list<string>  $addressTypes
     * @return array{source_key: string, source_blog: string, addresses: list<array{source_type: string, source_id: string, url: string}>}
     */
    public function addressInventory(string $path, string $blog, string $sourceKey, array $addressTypes): array
    {
        if ($addressTypes === []) {
            throw new InvalidArgumentException('Map at least one source type to collect WXR addresses.');
        }

        $addresses = [];
        foreach ($this->read($path, $blog, null, $addressTypes)['rows'] as $row) {
            if (isset($row['permalink'])) {
                $addresses[] = ['source_type' => $row['type'], 'source_id' => $row['id'], 'url' => $row['permalink']];
            }
        }

        return ['source_key' => $sourceKey, 'source_blog' => $blog, 'addresses' => $addresses];
    }

    /**
     * @param  list<string>  $addressTypes
     * @return Source
     */
    public function read(
        string $path, string $blog, ?WordPressBodyRead $bodies = null, array $addressTypes = [],
        bool $taxonomies = false, bool $allowIncompleteAddresses = false,
    ): array {
        if (! class_exists(XMLReader::class)) {
            throw new InvalidArgumentException('WXR preview requires PHP XMLReader.');
        }

        $source = realpath($path);
        $file = $source !== false && is_file($source) ? @fopen($source, 'rb') : false;
        if ($file === false) {
            throw new InvalidArgumentException('Provide a readable local WXR export.');
        }

        $snapshot = tmpfile();
        if ($snapshot === false) {
            fclose($file);

            throw new InvalidArgumentException('Unable to prepare a local WXR snapshot.');
        }

        try {
            if (stream_copy_to_stream($file, $snapshot) === false || ! rewind($snapshot)) {
                throw new InvalidArgumentException('Unable to copy the local WXR export.');
            }
            $hash = hash_init('sha256');
            hash_update_stream($hash, $snapshot);
            if (! rewind($snapshot)) {
                throw new InvalidArgumentException('Unable to fingerprint the local WXR export.');
            }

            return ['sha256' => hash_final($hash), 'blog' => $blog, ...$this->parse($snapshot, $blog, $bodies, $addressTypes, $taxonomies, $allowIncompleteAddresses)];
        } finally {
            fclose($file);
            fclose($snapshot);
        }
    }

    /**
     * @param  resource  $snapshot
     * @param  list<string>  $addressTypes
     * @return array{rows: list<SourceRow>, terms?: list<Term>}
     */
    private function parse($snapshot, string $blog, ?WordPressBodyRead $bodies, array $addressTypes, bool $taxonomies, bool $allowIncompleteAddresses): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $flags = LIBXML_NONET;
            if (defined('LIBXML_NO_XXE')) {
                $flags |= LIBXML_NO_XXE;
            }
            $reader = XMLReader::fromStream($snapshot, flags: $flags);
            $reader->setParserProperty(XMLReader::LOADDTD, false);
            $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
            try {
                return $this->rows($reader, $blog, $bodies, $addressTypes, $taxonomies, $allowIncompleteAddresses);
            } finally {
                $reader->close();
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @param  list<string>  $addressTypes
     * @return array{rows: list<SourceRow>, terms?: list<Term>}
     */
    private function rows(XMLReader $reader, string $blog, ?WordPressBodyRead $bodies, array $addressTypes, bool $taxonomies, bool $allowIncompleteAddresses): array
    {
        $version = null;
        $address = null;
        $namespace = null;
        $rss = false;
        $channel = false;
        $channelSeen = false;
        $rows = [];
        $terms = [];
        $termDeclarations = [];
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new InvalidArgumentException('A WXR export cannot declare a document type.');
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 1 && $reader->name === 'channel') {
                $channel = false;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->depth === 0) {
                $rss = $reader->name === 'rss' && $reader->namespaceURI === '' && $reader->getAttribute('version') === '2.0';
            } elseif ($rss && $reader->depth === 1 && $reader->name === 'channel' && $reader->namespaceURI === '') {
                if ($channelSeen) {
                    throw new InvalidArgumentException('A WXR export must contain one channel.');
                }
                $channel = true;
                $channelSeen = true;
            }
            if (! $channel || $reader->depth !== 2) {
                continue;
            }

            if (in_array($reader->namespaceURI, self::WP, true) && in_array($reader->localName, ['wxr_version', 'base_blog_url'], true)) {
                $namespace ??= $reader->namespaceURI;
                if ($reader->namespaceURI !== $namespace) {
                    throw new InvalidArgumentException('The WXR export mixes WordPress namespaces.');
                }
                if ($reader->localName === 'wxr_version' && $version === null) {
                    $version = self::text($reader->expand());
                } elseif ($reader->localName === 'base_blog_url' && $address === null) {
                    $address = self::text($reader->expand());
                } else {
                    throw new InvalidArgumentException('The WXR export repeats source metadata.');
                }
            } elseif ($reader->name === 'item' && $reader->namespaceURI === '') {
                if ($namespace === null) {
                    throw new InvalidArgumentException('WXR source metadata must precede its items.');
                }
                $rows[] = $this->item($reader, $namespace, $bodies, $addressTypes, $taxonomies, $allowIncompleteAddresses);
            } elseif ($taxonomies && in_array($reader->namespaceURI, self::WP, true)
                && in_array($reader->localName, ['category', 'tag', 'term'], true)) {
                if ($namespace !== $reader->namespaceURI) {
                    throw new InvalidArgumentException('WXR source metadata must precede its term declarations in the same namespace.');
                }
                self::appendTerm($terms, $termDeclarations, self::term($reader, $namespace), $reader->localName === 'term');
            }
        }
        if (libxml_get_last_error() !== false || $version !== '1.2' || $address !== $blog || $rows === []) {
            throw new InvalidArgumentException('Expected a complete WXR 1.2 export for the confirmed blog address.');
        }

        if (count(array_unique(array_column($rows, 'id'))) !== count($rows)) {
            throw new InvalidArgumentException('The WXR export repeats a post ID.');
        }
        usort($rows, static fn (array $first, array $second): int => strnatcmp($first['id'], $second['id']));

        return ['rows' => $rows, ...($taxonomies ? ['terms' => $terms] : [])];
    }

    /**
     * @param  list<string>  $addressTypes
     * @return SourceRow
     */
    private function item(XMLReader $reader, string $namespace, ?WordPressBodyRead $bodies, array $addressTypes, bool $taxonomies, bool $allowIncompleteAddresses): array
    {
        $document = new DOMDocument;
        $item = $reader->expand($document);
        if (! $item instanceof DOMElement) {
            throw new InvalidArgumentException('Unable to read a WXR item.');
        }

        $document->appendChild($item);
        $xpath = new DOMXPath($document, false);
        $xpath->registerNamespace('wp', $namespace);
        $xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $xpath->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');
        $xpath->registerNamespace('excerpt', 'http://wordpress.org/export/1.2/excerpt/');
        $xpath->registerNamespace('secure_excerpt', 'https://wordpress.org/export/1.2/excerpt/');
        $parts = [];
        foreach (self::FIELDS as $key => $selector) {
            $parts[$key] = self::one($xpath, $selector, $item, decodeCdata: $key === 'title');
        }
        $excerpt = $xpath->evaluate('string((excerpt:encoded | secure_excerpt:encoded)[string-length(.) > 0])', $item);
        if (is_string($excerpt) && $excerpt !== '') {
            $parts['excerpt_sha256'] = hash('sha256', $excerpt);
        }
        $commentCount = $xpath->evaluate('count(wp:comment)', $item);
        if (is_float($commentCount) && $commentCount > 0) {
            $parts['comment_count'] = (string) (int) $commentCount;
        }
        if ($xpath->evaluate('boolean(dc:creator[normalize-space(.) != ""])', $item) === true) {
            $parts['has_author'] = true;
        }
        if ($xpath->evaluate('boolean(wp:post_password/*)', $item) === true) {
            throw new InvalidArgumentException('A WXR password marker contains an unexpected element.');
        }
        $protected = $xpath->evaluate('boolean(wp:post_password[string-length(.) > 0])', $item) === true;
        if ($protected) {
            $parts['password_protected'] = true;
        }
        if (preg_match('/^[1-9][0-9]{0,63}$/D', $parts['id']) !== 1) {
            throw new InvalidArgumentException('A WXR item has an invalid post ID.');
        }
        if (! $protected && $parts['type'] !== 'attachment' && $parts['status'] === 'publish' && in_array($parts['type'], $addressTypes, true)) {
            try {
                $parts['permalink'] = self::permalink($xpath, $item, $parts['id']);
            } catch (InvalidArgumentException $failure) {
                if (! $allowIncompleteAddresses) {
                    throw $failure;
                }
            }
        }

        $meta = [];
        $nodes = $xpath->query('wp:postmeta', $item);
        if ($nodes === false) {
            throw new InvalidArgumentException('Unable to read WXR post metadata.');
        }
        foreach ($nodes as $node) {
            $key = self::one($xpath, 'wp:meta_key', $node);
            if ($key === '') {
                throw new InvalidArgumentException('A WXR item has an empty metadata key.');
            }
            $meta[$key][] = self::one($xpath, 'wp:meta_value', $node);
        }
        $content = $parts['content'];
        unset($parts['content']);

        $body = [];
        if ($bodies?->selects($parts['type'], $parts['status']) === true) {
            $password = $xpath->query('wp:post_password', $item);
            $body = match (true) {
                $password === false || $password->length !== 1 => ['body_finding' => 'body-password-status-unavailable'],
                default => $bodies->collect($content, $protected),
            };
        }

        $taxonomy = $xpath->evaluate('boolean(category[@domain])', $item) === true
            ? ['has_taxonomy_links' => true]
            : [];

        if ($taxonomies) {
            $taxonomy['memberships'] = self::memberships($xpath, $item);
        }

        return $parts + ['content_sha256' => hash('sha256', $content), 'meta' => $meta] + $body + $taxonomy;
    }

    private static function permalink(DOMXPath $xpath, DOMElement $item, string $id): string
    {
        try {
            $url = self::one($xpath, 'link', $item);
        } catch (InvalidArgumentException $failure) {
            throw new InvalidArgumentException("Published WXR item {$id} needs exactly one link value.", previous: $failure);
        }
        $parts = parse_url($url);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            throw new InvalidArgumentException("Published WXR item {$id} needs an absolute HTTP or HTTPS link without credentials.");
        }

        return $url;
    }

    /**
     * WordPress can describe a category or tag in both its dedicated element and a generic term element.
     * Keep conflicts and repeated declarations of the same kind for the taxonomy map to refuse.
     *
     * @param  list<Term>  $terms
     * @param  array<string, array{index: int, generic: bool, paired: bool}>  $declarations
     * @param  Term  $term
     */
    private static function appendTerm(array &$terms, array &$declarations, array $term, bool $generic): void
    {
        $key = $term['taxonomy']."\0".$term['id'];
        $first = $declarations[$key] ?? null;
        if ($first === null) {
            $declarations[$key] = ['index' => count($terms), 'generic' => $generic, 'paired' => false];
        } elseif (! $first['paired'] && $first['generic'] !== $generic && $terms[$first['index']] === $term) {
            $declarations[$key]['paired'] = true;

            return;
        }

        $terms[] = $term;
    }

    /** @return Term */
    private static function term(XMLReader $reader, string $namespace): array
    {
        $document = new DOMDocument;
        $term = $reader->expand($document);
        if (! $term instanceof DOMElement) {
            throw new InvalidArgumentException('Unable to read a WXR term.');
        }
        $document->appendChild($term);
        $xpath = new DOMXPath($document, false);
        $xpath->registerNamespace('wp', $namespace);
        [$taxonomy, $slug, $title, $parent] = match ($term->localName) {
            'category' => ['category', 'wp:category_nicename', 'wp:cat_name', 'wp:category_parent'],
            'tag' => ['post_tag', 'wp:tag_slug', 'wp:tag_name', null],
            default => [self::one($xpath, 'wp:term_taxonomy', $term), 'wp:term_slug', 'wp:term_name', 'wp:term_parent'],
        };

        return [
            'taxonomy' => $taxonomy, 'id' => self::one($xpath, 'wp:term_id', $term),
            'slug' => self::one($xpath, $slug, $term),
            'title' => self::one($xpath, $title, $term, optional: true, decodeCdata: true),
            // Navigation menu terms emitted by WordPress omit the parent element.
            'parent' => $parent === null ? '' : self::one($xpath, $parent, $term, optional: $taxonomy === 'nav_menu'),
        ];
    }

    /** @return list<Membership> */
    private static function memberships(DOMXPath $xpath, DOMElement $item): array
    {
        $nodes = $xpath->query('category[@domain]', $item);
        if ($nodes === false) {
            throw new InvalidArgumentException('Unable to read WXR taxonomy membership.');
        }
        $memberships = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $memberships[] = ['taxonomy' => $node->getAttribute('domain'), 'slug' => $node->getAttribute('nicename')];
            }
        }

        return $memberships;
    }

    private static function one(DOMXPath $xpath, string $selector, DOMNode $node, bool $optional = false, bool $decodeCdata = false): string
    {
        $result = $xpath->query($selector, $node);
        if ($optional && $result !== false && $result->length === 0) {
            return '';
        }
        if ($result === false || $result->length !== 1) {
            throw new InvalidArgumentException('A WXR item is missing a required value or repeats it.');
        }

        return self::text($result->item(0), $decodeCdata);
    }

    private static function text(mixed $node, bool $decodeCdata = false): string
    {
        if (! $node instanceof DOMElement) {
            throw new InvalidArgumentException('Unable to read a WXR text value.');
        }
        $decoded = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                throw new InvalidArgumentException('A WXR text value contains an unexpected element.');
            }
            if ($decodeCdata && $child instanceof DOMText) {
                // WordPress puts its HTML-escaped title in CDATA. The XML parser already decoded ordinary text.
                $decoded .= $child instanceof DOMCdataSection ? html_entity_decode($child->data, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $child->data;
            }
        }

        return $decodeCdata ? $decoded : $node->textContent;
    }
}
