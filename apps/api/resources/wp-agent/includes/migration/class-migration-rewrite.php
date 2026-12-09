<?php

declare(strict_types=1);

/**
 * Adressumbau für den Klon→Live-Tausch.
 * Serilisierte PHP-Werte werden geparst und mit neuen Längen geschrieben.
 * Ein zweiter Lauf ändert das Ergebnis nicht.
 */
final class WWC_Migration_Rewrite
{
    /**
     * @param  array{clone_url:string,live_url:string,clone_path?:string,live_path?:string}  $map
     */
    public static function rewrite(string $value, array $map): string
    {
        $pairs = self::pairs($map);
        if (self::looksSerialized($value)) {
            try {
                $pos = 0;
                $parsed = self::parse($value, $pos, $pairs);
                if ($pos === strlen($value)) {
                    return $parsed;
                }
            } catch (InvalidArgumentException) {
                // Kein gültiges Serialisat: als Text behandeln.
            }
        }

        return self::rewritePlain($value, $pairs);
    }

    /**
     * @param  array{clone_url:string,live_url:string,clone_path?:string,live_path?:string}  $map
     * @return list<array{0:string,1:string}>
     */
    public static function pairs(array $map): array
    {
        $clone = rtrim((string) ($map['clone_url'] ?? ''), '/');
        $live = rtrim((string) ($map['live_url'] ?? ''), '/');
        $clonePath = self::pathPrefix((string) ($map['clone_path'] ?? ''));
        if ($clonePath === '' && $clone !== '') {
            $fromUrl = (string) (parse_url($clone, PHP_URL_PATH) ?: '');
            $clonePath = self::pathPrefix($fromUrl);
        }
        $livePath = self::pathPrefix((string) ($map['live_path'] ?? ''));
        if (($map['live_path'] ?? null) === null && $live !== '') {
            $livePath = self::pathPrefix((string) (parse_url($live, PHP_URL_PATH) ?: ''));
        }

        $pairs = [];
        $add = static function (string $from, string $to) use (&$pairs): void {
            if ($from === '' || $from === $to) {
                return;
            }
            $pairs[] = [$from, $to];
        };

        if ($clone !== '' && $live !== '') {
            $add(str_replace('/', '\\/', $clone), str_replace('/', '\\/', $live));
            $cloneBare = (string) preg_replace('#^https?:#i', '', $clone);
            $liveBare = (string) preg_replace('#^https?:#i', '', $live);
            $add(str_replace('/', '\\/', $cloneBare), str_replace('/', '\\/', $liveBare));
            $add($clone, $live);
            $add($cloneBare, $liveBare);
        }
        if ($clonePath !== '') {
            $add(str_replace('/', '\\/', $clonePath), str_replace('/', '\\/', $livePath));
            $add($clonePath, $livePath);
        }

        usort($pairs, static fn (array $a, array $b): int => strlen($b[0]) <=> strlen($a[0]));

        return $pairs;
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     */
    public static function rewritePlain(string $value, array $pairs): string
    {
        $value = preg_replace_callback(
            '/\[vc_raw_html(\s[^\]]*)?\]\s*([A-Za-z0-9+\/=]+)\s*\[\/vc_raw_html\]/',
            static function (array $match) use ($pairs): string {
                $decoded = base64_decode($match[2], true);
                if ($decoded === false) {
                    return $match[0];
                }
                $text = rawurldecode($decoded);
                $text = self::replacePairs($text, $pairs);

                return '[vc_raw_html'.$match[1].']'.base64_encode(rawurlencode($text)).'[/vc_raw_html]';
            },
            $value
        ) ?? $value;

        return self::replacePairs($value, $pairs);
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     */
    public static function replacePairs(string $value, array $pairs): string
    {
        foreach ($pairs as [$from, $to]) {
            if ($from === '' || ! str_contains($value, $from)) {
                continue;
            }
            if (str_starts_with($from, '/') || str_starts_with($from, '\\/')) {
                $pattern = '#'.preg_quote($from, '#').'(?=$|[/?\#"\'\s<\\\\])#';
                $value = preg_replace($pattern, $to, $value) ?? $value;
                continue;
            }
            $value = str_replace($from, $to, $value);
        }

        return $value;
    }

    public static function looksSerialized(string $data): bool
    {
        if ($data === 'N;' || $data === 'b:0;' || $data === 'b:1;') {
            return true;
        }
        if (strlen($data) < 4 || ($data[1] ?? '') !== ':') {
            return false;
        }
        $last = $data[strlen($data) - 1];
        if ($last !== ';' && $last !== '}') {
            return false;
        }

        return (bool) preg_match('/^(?:s|a|O|C|d|i|b):/', $data);
    }

    private static function pathPrefix(string $path): string
    {
        $path = '/'.trim($path, '/');

        return $path === '/' ? '' : $path;
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     */
    private static function parse(string $data, int &$pos, array $pairs): string
    {
        $type = $data[$pos] ?? '';

        return match ($type) {
            's' => self::parseString($data, $pos, $pairs),
            'a' => self::parseArray($data, $pos, $pairs),
            'O' => self::parseObject($data, $pos, $pairs),
            'C' => self::copyCustom($data, $pos),
            'N' => self::copyLiteral($data, $pos, 'N;'),
            'b', 'i', 'd' => self::copyScalar($data, $pos),
            default => throw new InvalidArgumentException('Unbekannter Serialisierungstyp.'),
        };
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     */
    private static function parseString(string $data, int &$pos, array $pairs): string
    {
        if (! preg_match('/\Gs:(\d+):"/', $data, $match, 0, $pos)) {
            throw new InvalidArgumentException('Ungültige serialisierte Zeichenkette.');
        }
        $length = (int) $match[1];
        $start = $pos + strlen($match[0]);
        if ($start + $length + 2 > strlen($data) || substr($data, $start + $length, 2) !== '";') {
            throw new InvalidArgumentException('Abgeschnittene serialisierte Zeichenkette.');
        }
        $content = substr($data, $start, $length);
        $pos = $start + $length + 2;

        $rewritten = self::rewritePlain($content, $pairs);
        if (self::looksSerialized($content)) {
            try {
                $inner = 0;
                $parsed = self::parse($content, $inner, $pairs);
                if ($inner === strlen($content)) {
                    $rewritten = $parsed;
                }
            } catch (InvalidArgumentException) {
                $rewritten = self::rewritePlain($content, $pairs);
            }
        }

        return 's:'.strlen($rewritten).':"'.$rewritten.'";';
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     */
    private static function parseArray(string $data, int &$pos, array $pairs): string
    {
        if (! preg_match('/\Ga:(\d+):\{/', $data, $match, 0, $pos)) {
            throw new InvalidArgumentException('Ungültiges serialisiertes Array.');
        }
        $count = (int) $match[1];
        $pos += strlen($match[0]);
        $out = 'a:'.$count.':{';
        for ($i = 0; $i < $count; $i++) {
            $out .= self::parse($data, $pos, $pairs);
            $out .= self::parse($data, $pos, $pairs);
        }
        if (($data[$pos] ?? '') !== '}') {
            throw new InvalidArgumentException('Array nicht geschlossen.');
        }
        $pos++;

        return $out.'}';
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     */
    private static function parseObject(string $data, int &$pos, array $pairs): string
    {
        if (! preg_match('/\GO:(\d+):"/', $data, $match, 0, $pos)) {
            throw new InvalidArgumentException('Ungültiges serialisiertes Objekt.');
        }
        $classLength = (int) $match[1];
        $start = $pos + strlen($match[0]);
        if ($start + $classLength + 1 > strlen($data)) {
            throw new InvalidArgumentException('Abgeschnittenes Objekt.');
        }
        $class = substr($data, $start, $classLength);
        $pos = $start + $classLength;
        if (! preg_match('/\G":(\d+):\{/', $data, $countMatch, 0, $pos)) {
            throw new InvalidArgumentException('Objekt ohne Eigenschaften.');
        }
        $count = (int) $countMatch[1];
        $pos += strlen($countMatch[0]);
        $out = 'O:'.strlen($class).':"'.$class.'":'.$count.':{';
        for ($i = 0; $i < $count; $i++) {
            $out .= self::parse($data, $pos, $pairs);
            $out .= self::parse($data, $pos, $pairs);
        }
        if (($data[$pos] ?? '') !== '}') {
            throw new InvalidArgumentException('Objekt nicht geschlossen.');
        }
        $pos++;

        return $out.'}';
    }

    private static function copyCustom(string $data, int &$pos): string
    {
        if (! preg_match('/\GC:(\d+):"/', $data, $match, 0, $pos)) {
            throw new InvalidArgumentException('Ungültige eigene Serialisierung.');
        }
        $classLength = (int) $match[1];
        $start = $pos + strlen($match[0]);
        $afterClass = $start + $classLength;
        if (! preg_match('/\G":(\d+):\{/', $data, $sizeMatch, 0, $afterClass)) {
            throw new InvalidArgumentException('Eigene Serialisierung ohne Länge.');
        }
        $bytes = (int) $sizeMatch[1];
        $payloadStart = $afterClass + strlen($sizeMatch[0]);
        $end = $payloadStart + $bytes;
        if ($end > strlen($data) || ($data[$end] ?? '') !== '}') {
            throw new InvalidArgumentException('Abgeschnittene eigene Serialisierung.');
        }
        $slice = substr($data, $pos, $end + 1 - $pos);
        $pos = $end + 1;

        return $slice;
    }

    private static function copyLiteral(string $data, int &$pos, string $literal): string
    {
        if (substr($data, $pos, strlen($literal)) !== $literal) {
            throw new InvalidArgumentException('Unerwartetes Literal.');
        }
        $pos += strlen($literal);

        return $literal;
    }

    private static function copyScalar(string $data, int &$pos): string
    {
        if (! preg_match('/\G[bid]:(?:[0-9.E+-]+|INF|-INF|NAN);/', $data, $match, 0, $pos)) {
            throw new InvalidArgumentException('Ungültiger Skalar.');
        }
        $pos += strlen($match[0]);

        return $match[0];
    }
}
