<?php

namespace RRZE\MultisiteManager\CLI\Import;

PHP_SAPI === 'cli' || exit;

/**
 * Reads and checks a WordPress export file (WXR).
 *
 * The file is streamed with XMLReader, so large exports do not have to fit
 * into memory. External entities are not loaded (LIBXML_NONET, no
 * LIBXML_NOENT). Does not depend on WordPress.
 */
class WxrFile {
    public const ERROR_NOT_READABLE = 1;
    public const ERROR_EMPTY = 2;
    public const ERROR_MALFORMED = 3;
    public const ERROR_NOT_WXR = 4;
    public const ERROR_NO_ITEMS = 5;
    public const ERROR_NO_XMLREADER = 6;

    // Namespace of the WordPress export elements, followed by the version
    // (e.g. http://wordpress.org/export/1.2/).
    private const WP_NAMESPACE_PREFIX = 'http://wordpress.org/export/';

    // Control characters that XML 1.0 forbids everywhere, CDATA included:
    // C0 controls except tab, line feed and carriage return. WordPress
    // exports them unchanged if they are in the content (e.g. ESC from
    // pasted terminal output); libxml then reports "not proper UTF-8".
    private const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F]/';
    private const CONTROL_NAMES = [0x00 => 'NUL', 0x07 => 'BEL', 0x08 => 'BS', 0x0B => 'VT', 0x0C => 'FF', 0x1B => 'ESC'];

    private string $file;

    public function __construct(string $file) {
        $this->file = $file;
    }

    public function getFile(): string {
        return $this->file;
    }

    /**
     * @return array{
     *     wxr_version: string,
     *     base_site_url: string,
     *     base_blog_url: string,
     *     items: int,
     *     post_types: array<string, int>,
     *     image_sizes: array<string, array{width: int, height: int, count: int}>,
     *     themes: array<string, string>
     * } Post types sorted by count, highest first. image_sizes: sizes found in
     *   the attachment metadata (_wp_attachment_metadata) of the source, with
     *   the largest width and height seen and the number of attachments.
     *   themes: theme slug => where it was found (wp_theme, custom_css).
     * @throws \RuntimeException With one of the ERROR_* codes.
     */
    public function analyze(): array {
        if (!class_exists(\XMLReader::class)) {
            throw new \RuntimeException('The PHP extension xmlreader is missing.', self::ERROR_NO_XMLREADER);
        }
        if (!is_file($this->file) || !is_readable($this->file)) {
            throw new \RuntimeException(sprintf('%s is not readable.', $this->file), self::ERROR_NOT_READABLE);
        }
        if (filesize($this->file) === 0) {
            throw new \RuntimeException(sprintf('%s is empty.', $this->file), self::ERROR_EMPTY);
        }

        $result = [
            'wxr_version' => '',
            'base_site_url' => '',
            'base_blog_url' => '',
            'items' => 0,
            'post_types' => [],
            'image_sizes' => [],
            'themes' => [],
        ];
        // State within the current item and post meta entry.
        $postName = '';
        $metaKey = '';

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $reader = new \XMLReader();
            if (!$reader->open($this->file, null, LIBXML_PARSEHUGE | LIBXML_NONET)) {
                throw new \RuntimeException($this->libxmlMessage(), self::ERROR_MALFORMED);
            }

            while ($reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }

                if ($reader->namespaceURI === '') {
                    if ($reader->localName === 'item') {
                        $result['items']++;
                        $postName = '';
                    } elseif ($reader->localName === 'category' && $reader->getAttribute('domain') === 'wp_theme') {
                        // Block themes: templates and global styles name their theme.
                        $slug = trim((string)$reader->getAttribute('nicename'));
                        if ($slug !== '') {
                            $result['themes'][$slug] = 'wp_theme';
                        }
                    }
                    continue;
                }

                if (!str_starts_with((string)$reader->namespaceURI, self::WP_NAMESPACE_PREFIX)) {
                    continue;
                }

                switch ($reader->localName) {
                    case 'wxr_version':
                        $result['wxr_version'] = trim($reader->readString());
                        break;
                    case 'base_site_url':
                        $result['base_site_url'] = trim($reader->readString());
                        break;
                    case 'base_blog_url':
                        $result['base_blog_url'] = trim($reader->readString());
                        break;
                    case 'post_type':
                        $type = trim($reader->readString());
                        if ($type !== '') {
                            $result['post_types'][$type] = ($result['post_types'][$type] ?? 0) + 1;
                        }
                        // Additional CSS is stored per theme: post_name = stylesheet.
                        if ($type === 'custom_css' && $postName !== '') {
                            $result['themes'][$postName] ??= 'custom_css';
                        }
                        break;
                    case 'post_name':
                        $postName = trim($reader->readString());
                        break;
                    case 'meta_key':
                        $metaKey = trim($reader->readString());
                        break;
                    case 'meta_value':
                        if ($metaKey === '_wp_attachment_metadata') {
                            $this->collectImageSizes($reader->readString(), $result['image_sizes']);
                        }
                        $metaKey = '';
                        break;
                }
            }
            $reader->close();

            if ($this->hasLibxmlErrors()) {
                throw new \RuntimeException($this->libxmlMessage(), self::ERROR_MALFORMED);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($result['wxr_version'] === '') {
            throw new \RuntimeException('The file is XML but not a WordPress export (WXR).', self::ERROR_NOT_WXR);
        }
        if ($result['items'] === 0) {
            throw new \RuntimeException('The export file contains no items.', self::ERROR_NO_ITEMS);
        }

        arsort($result['post_types']);
        ksort($result['image_sizes']);

        return $result;
    }

    /**
     * Yields the items of the export with the fields the WordPress Importer
     * uses to recognize existing content. Post meta, terms and comments are
     * not read. Call analyze() first: this method does not check the file.
     *
     * @return \Generator<int, array{post_id: int, post_type: string, post_title: string,
     *     post_date: string, post_name: string, status: string, guid: string, attachment_url: string}>
     * @throws \RuntimeException If the file cannot be opened (ERROR_MALFORMED).
     */
    public function items(): \Generator {
        $reader = new \XMLReader();
        if (!$reader->open($this->file, null, LIBXML_PARSEHUGE | LIBXML_NONET)) {
            throw new \RuntimeException(sprintf('%s cannot be opened.', $this->file), self::ERROR_MALFORMED);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== 'item' || $reader->namespaceURI !== '') {
                    continue;
                }

                $node = $reader->expand();
                if (!$node instanceof \DOMNode) {
                    continue;
                }

                $item = [
                    'post_id' => 0,
                    'post_type' => '',
                    'post_title' => '',
                    'post_date' => '',
                    'post_name' => '',
                    'status' => '',
                    'guid' => '',
                    'attachment_url' => '',
                ];
                foreach ($node->childNodes as $child) {
                    if (!$child instanceof \DOMElement) {
                        continue;
                    }
                    $namespace = (string)$child->namespaceURI;
                    if ($namespace === '' && in_array($child->localName, ['title', 'guid'], true)) {
                        $item[$child->localName === 'title' ? 'post_title' : 'guid'] = trim($child->textContent);
                    } elseif (str_starts_with($namespace, self::WP_NAMESPACE_PREFIX)
                        && in_array($child->localName, ['post_id', 'post_type', 'post_date', 'post_name', 'status', 'attachment_url'], true)) {
                        $item[$child->localName] = trim($child->textContent);
                    }
                }
                $item['post_id'] = (int)$item['post_id'];

                // No next() here: read() would then step into the following
                // item and skip it.
                yield $item;
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Finds control characters that are not allowed in XML.
     *
     * @param int $maxLines Number of line numbers to collect.
     * @return array{count: int, line_count: int, lines: int[], characters: array<string, int>}
     *         Total count, number of affected lines, first line numbers,
     *         count per character name (e.g. "ESC").
     * @throws \RuntimeException If the file cannot be read (ERROR_NOT_READABLE).
     */
    public function findControlCharacters(int $maxLines = 10): array {
        $result = ['count' => 0, 'line_count' => 0, 'lines' => [], 'characters' => []];

        $handle = $this->open('rb');
        $number = 0;
        while (($line = fgets($handle)) !== false) {
            $number++;
            if (!preg_match_all(self::CONTROL_CHARACTERS, $line, $matches)) {
                continue;
            }

            $result['count'] += count($matches[0]);
            $result['line_count']++;
            if (count($result['lines']) < $maxLines) {
                $result['lines'][] = $number;
            }
            foreach ($matches[0] as $character) {
                $code = ord($character);
                $name = self::CONTROL_NAMES[$code] ?? sprintf('0x%02X', $code);
                $result['characters'][$name] = ($result['characters'][$name] ?? 0) + 1;
            }
        }
        fclose($handle);

        arsort($result['characters']);

        return $result;
    }

    /**
     * Writes a copy without the control characters that are not allowed in
     * XML. The file itself stays unchanged.
     *
     * @return int Number of removed characters.
     * @throws \RuntimeException If a file cannot be read or written.
     */
    public function writeWithoutControlCharacters(string $target): int {
        $source = $this->open('rb');
        $copy = @fopen($target, 'xb');
        if ($copy === false) {
            fclose($source);
            throw new \RuntimeException(sprintf('%s cannot be created.', $target));
        }

        $removed = 0;
        try {
            while (($line = fgets($source)) !== false) {
                $clean = preg_replace(self::CONTROL_CHARACTERS, '', $line, -1, $count);
                $removed += $count;
                if (fwrite($copy, (string)$clean) === false) {
                    throw new \RuntimeException(sprintf('%s cannot be written (disk full?).', $target));
                }
            }
        } catch (\RuntimeException $e) {
            fclose($copy);
            @unlink($target);
            throw $e;
        } finally {
            fclose($source);
        }

        if (!fclose($copy)) {
            @unlink($target);
            throw new \RuntimeException(sprintf('%s cannot be written (disk full?).', $target));
        }

        return $removed;
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private function open(string $mode) {
        $handle = is_file($this->file) ? @fopen($this->file, $mode) : false;
        if ($handle === false) {
            throw new \RuntimeException(sprintf('%s is not readable.', $this->file), self::ERROR_NOT_READABLE);
        }

        return $handle;
    }

    /**
     * Adds the sizes of one attachment's metadata (serialized PHP array).
     * The data comes from a foreign file: unserialize() creates no objects
     * (allowed_classes false), and only plain integers are used.
     *
     * @param array<string, array{width: int, height: int, count: int}> $sizes
     */
    private function collectImageSizes(string $serialized, array &$sizes): void {
        $serialized = trim($serialized);
        if ($serialized === '' || !str_starts_with($serialized, 'a:')) {
            return;
        }

        $data = @unserialize($serialized, ['allowed_classes' => false, 'max_depth' => 8]);
        if (!is_array($data) || !is_array($data['sizes'] ?? null)) {
            return;
        }

        foreach ($data['sizes'] as $name => $size) {
            if (!is_string($name) || !is_array($size)) {
                continue;
            }
            $width = (int)($size['width'] ?? 0);
            $height = (int)($size['height'] ?? 0);
            $entry = $sizes[$name] ?? ['width' => 0, 'height' => 0, 'count' => 0];
            $entry['width'] = max($entry['width'], $width);
            $entry['height'] = max($entry['height'], $height);
            $entry['count']++;
            $sizes[$name] = $entry;
        }
    }

    private function hasLibxmlErrors(): bool {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                return true;
            }
        }

        return false;
    }

    private function libxmlMessage(): string {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                return sprintf('%s (line %d)', trim($error->message), $error->line);
            }
        }

        return 'The file could not be read as XML.';
    }
}
