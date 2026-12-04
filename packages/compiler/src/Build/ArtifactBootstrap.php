<?php
declare(strict_types=1);

namespace Spp\Build;

/** @internal Generate native loader code and copy only recognized WordPress metadata. */
final class ArtifactBootstrap
{
    private const FIELDS = [
        'Plugin Name', 'Plugin URI', 'Version', 'Description', 'Author', 'Author URI', 'Text Domain',
        'Domain Path', 'Network', 'Requires at least', 'Requires PHP', 'Update URI', 'Requires Plugins', 'Site Wide Only',
        'License', 'License URI', 'Theme Status', 'Changelog URI'
    ];

    public static function headers(string $source): array
    {
        $headers = [];
        foreach (token_get_all(substr($source, 0, 8192)) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $comment = str_replace(["\r\n", "\r"], "\n", $token[1]);
            foreach (self::FIELDS as $field) {
                if (isset($headers[$field])
                    || !preg_match('/^[ \t\/*#@]*' . preg_quote($field, '/') . ':(.*)$/mi', $comment, $match)) {
                    continue;
                }
                $headers[$field] = trim(explode('*/', $match[1], 2)[0]);
            }
        }
        return array_key_exists('Plugin Name', $headers) ? self::checked($headers) : [];
    }

    public static function php(string $path, string $id, array $headers, bool $guard = false): string
    {
        $depth = substr_count($path, '/');
        $root = $depth === 0 ? '__DIR__' : 'dirname(__DIR__, ' . $depth . ')';
        return "<?php\n" . self::comment($headers) . strtr(<<<'BOOTSTRAP'
declare(strict_types=1);
@GUARD@
return (static function (): object {
    $root = @ROOT@;
    $entry = $root . DIRECTORY_SEPARATOR . 'spp-runtime' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    if (realpath($entry) !== $entry || !is_file($entry) || !is_readable($entry)) {
        throw new \RuntimeException('SPP_RUNTIME_UNAVAILABLE');
    }
    $load = require $entry;
    if (!$load instanceof \Closure) {
        throw new \RuntimeException('SPP_RUNTIME_UNAVAILABLE');
    }
    return $load(@ID@, __FILE__);
})();
BOOTSTRAP, [
            '@ROOT@' => $root,
            '@ID@' => var_export($id, true),
            '@GUARD@' => self::guard($guard),
        ]) . "\n";
    }

    /** Keep the conventional WordPress access guard as native glue when the source had it. */
    private static function guard(bool $guard): string
    {
        return $guard ? "if (!defined('ABSPATH')) { exit; }\n" : '';
    }

    public static function checked(array $headers): array
    {
        if ($headers === []) {
            return [];
        }
        if (($headers['Plugin Name'] ?? '') === '') {
            throw new BuildInputError('A WordPress plugin header must have a nonempty Plugin Name.');
        }
        $result = [];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $headers)) {
                continue;
            }
            $value = $headers[$field];
            if (!is_string($value) || strlen($value) > 1024 || preg_match('//u', $value) !== 1
                || preg_match('/[\x00-\x1F\x7F]|\*\/|\?>/', $value)) {
                throw new BuildInputError('A WordPress plugin header cannot be copied safely.');
            }
            $result[$field] = $value;
        }
        if (array_diff_key($headers, $result) !== []) {
            throw new BuildInputError('The generated bootstrap accepts only standard WordPress plugin headers.');
        }
        return $result;
    }

    private static function comment(array $headers): string
    {
        $headers = self::checked($headers);
        if ($headers === []) {
            return '';
        }
        $block = "/**\n";
        foreach ($headers as $field => $value) {
            $block .= " * $field: $value\n";
        }
        if (strlen($block) > 8000) {
            throw new BuildInputError('WordPress plugin headers must fit in the discovery window.');
        }
        return $block . " */\n";
    }
}
