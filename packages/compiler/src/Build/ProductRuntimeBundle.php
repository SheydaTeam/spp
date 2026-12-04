<?php
declare(strict_types=1);

namespace Spp\Build;

use Spp\Format\Spb\Keyring;
use Spp\Runtime\ArtifactLoader;
use Spp\Runtime\Runtime;

final class ProductRuntimeBundle
{
    public const ENTRY = ArtifactLoader::DIRECTORY . '/bootstrap.php';

    /** @internal */
    public static function create(ProtectedProductConfig $product, Keyring $keys, array $records): RuntimeDistribution
    {
        $root = dirname(__DIR__, 4);
        $input = $root . '/packages/runtime/distribution-files.txt';
        $paths = @file($input, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($paths === false || $paths === [] || count($paths) !== count(array_unique($paths))) {
            throw new BuildIoError('The runtime distribution inventory is missing or invalid.');
        }
        sort($paths, SORT_STRING);
        $originals = [];
        $hashes = [];
        foreach ($paths as $path) {
            $name = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (!preg_match('~\Apackages/(?:runtime|format)/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\z~D', $path)
                || realpath($name) !== $name || !is_file($name) || ($bytes = @file_get_contents($name)) === false) {
                throw new BuildIoError('A required runtime distribution file is unavailable.');
            }
            $originals[$path] = $bytes;
            $hashes[$path] = hash('sha256', $bytes);
        }
        $productId = $product->base()->manifest->productId();
        if ($keys->productId() !== $productId) {
            throw new BuildInputError('The public keyring must belong to the artifact product.');
        }
        $scope = 'SppProduct\\P' . hash('sha256', $productId . "\0" . Runtime::VERSION . "\0"
            . json_encode($hashes, JSON_THROW_ON_ERROR));
        $files = [];
        $required = [];
        foreach ($originals as $path => $bytes) {
            if (str_ends_with($path, '.php')) {
                $required[] = $path;
                // The already isolated, pinned provider remains byte-identical.
                if (!str_starts_with($path, 'packages/runtime/vendor/')) {
                    $bytes = self::scope($bytes, $scope);
                }
            }
            $files[ArtifactLoader::DIRECTORY . '/' . $path] = $bytes;
        }
        $public = array_map('bin2hex', $keys->publicKeys());
        ksort($public, SORT_STRING);
        ksort($records, SORT_STRING);
        [$hooks, $messages] = $product->base()->nativePolicy->configuration();
        $files[self::ENTRY] = self::entry($productId, $scope, $public, $records, $required, $hooks, $messages);
        ksort($files, SORT_STRING);
        $inventory = array_map(static fn (string $bytes): array => [
            'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        ], $files);
        return new RuntimeDistribution([
            'id' => hash('sha256', json_encode($inventory, JSON_THROW_ON_ERROR)),
            'version' => Runtime::VERSION,
            'formats' => [BuildConfig::FORMAT],
            'entryPoint' => self::ENTRY,
            'publicKeyIds' => array_map('strval', array_keys($public)),
            'files' => $inventory,
        ], $files);
    }

    private static function scope(string $php, string $prefix): string
    {
        $result = '';
        foreach (token_get_all($php) as $token) {
            if (is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $name = ltrim($token[1], '\\');
                if (str_starts_with($name, 'Spp\\')) {
                    $result .= ($name === $token[1] ? '' : '\\') . $prefix . '\\' . $name;
                    continue;
                }
            }
            $result .= is_array($token) ? $token[1] : $token;
        }
        return $result;
    }

    private static function entry(
        string $product, string $scope, array $keys, array $records, array $required, array $hooks, array $messages,
    ): string {
        return strtr(<<<'TEMPLATE'
<?php
declare(strict_types=1);

use @SCOPE@\Spp\Format\ImportPolicy;
use @SCOPE@\Spp\Format\Spb\Keyring;
use @SCOPE@\Spp\Runtime\ArtifactLoader;

return static function (string $id, string $bootstrapFile): ArtifactLoader {
    $records = @RECORDS@;
    $record = $records[$id] ?? null;
    if ($record === null) {
        throw new \RuntimeException('SPP_ENTRY');
    }
    foreach (@REQUIRED@ as $relative) {
        $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (realpath($file) !== $file || !is_file($file) || !is_readable($file)) {
            throw new \RuntimeException('SPP_RUNTIME_UNAVAILABLE');
        }
    }
    if (!class_exists(ArtifactLoader::class, false)) {
        require_once __DIR__ . '/packages/runtime/autoload.php';
    }
    return ArtifactLoader::load(
        dirname(__DIR__), $bootstrapFile, $id, $record['source'], $record['sha256'],
        new Keyring(@PRODUCT@, array_map('hex2bin', @KEYS@)),
        new ImportPolicy(@HOOKS@, @MESSAGES@), $record['functions'], $record['classes'],
    );
};
TEMPLATE, [
            '@SCOPE@' => $scope, '@PRODUCT@' => var_export($product, true), '@KEYS@' => var_export($keys, true),
            '@RECORDS@' => var_export($records, true), '@REQUIRED@' => var_export($required, true),
            '@HOOKS@' => var_export($hooks, true), '@MESSAGES@' => var_export($messages, true),
        ]) . "\n";
    }
}
