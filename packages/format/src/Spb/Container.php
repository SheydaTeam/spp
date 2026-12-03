<?php
declare(strict_types=1);

namespace Spp\Format\Spb;

use Spp\Format\InvalidBytecode;
use Spp\Format\Reader;
use Spp\Format\Wire;

final class DirectoryEntry
{
    public function __construct(public int $type, public int $offset, public int $length, public string $digest)
    {
    }
}

/** Parsed fields remain untrusted until the reader authenticates the header and sections. */
final class Header
{
    /** @param array<int, DirectoryEntry> $directory */
    public function __construct(
        public string $productId,
        public string $keyId,
        public string $uuid,
        public Version $runtimeMinimum,
        public Version $runtimeMaximum,
        public Version $phpMinimum,
        public Version $phpMaximum,
        public array $directory,
        public string $bytes,
    ) {
    }
}

final class Container
{
    public const MAGIC = "SPB\x00\x0d\x0a\x1a\x0a";
    public const BASE_SIZE = 66;
    public const RECORD_SIZE = 48;
    public const SIGN_SIZE = 64;
    public const DOMAIN = "Sheyda PHP Protector SPB signature v1\x00";
    private const VERSION = "\x00\x01\x00\x00";
    private const ZERO_DIGEST = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
        . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

    /**
     * Build the canonical header and unsigned payload. The final 64 bytes are reserved for the signature.
     *
     * @param array<string, string> $bytecode
     * @return array{string, string} Header, stored sections with the signature placeholder
     */
    public static function prepare(Manifest $manifest, string $keyId, array $bytecode, Limits $limits): array
    {
        self::checkPlatform();
        Identifier::check($keyId);
        $parts = [Section::SIGN => str_repeat("\x00", self::SIGN_SIZE)];
        foreach ($bytecode as $name => $payload) {
            $type = array_search($name, Section::NAMES, true);
            if ($type === false || $type === Section::META || $type === Section::SIGN || !is_string($payload)) {
                self::fail('Unknown executable section.');
            }
            $parts[$type] = $payload;
        }
        $parts[Section::META] = '';
        ksort($parts, SORT_NUMERIC);
        $types = array_keys($parts);
        self::required($parts);
        $tuple = self::tuple($manifest->runtime()->minimum(), $manifest->runtime()->maximum(),
            $manifest->php()->minimum(), $manifest->php()->maximum());
        $parts[Section::META] = self::mirror($manifest->productId(), $manifest->uuid(), $tuple)
            . self::version($manifest->compiler()) . Wire::string($manifest->buildId()) . Wire::unsigned(4, 0)
            . Wire::unsigned(2, count($types));
        foreach ($types as $type) {
            $parts[Section::META] .= Wire::unsigned(4, $type);
        }

        $productId = $manifest->productId();
        $headerSize = self::headerSize(strlen($productId), strlen($keyId), count($parts));
        $header = self::MAGIC . self::VERSION . Wire::unsigned(4, $headerSize) . Wire::unsigned(4, 0)
            . Wire::unsigned(2, strlen($productId)) . Wire::unsigned(2, strlen($keyId)) . $manifest->uuid()
            . $tuple . Wire::unsigned(2, count($parts)) . $productId . $keyId;
        $offset = $headerSize;
        foreach ($parts as $type => $payload) {
            $length = strlen($payload);
            self::bounds($type, $length, $limits->package() - $offset, $limits);
            $digest = $type === Section::SIGN ? self::ZERO_DIGEST : hash('sha256', $payload, true);
            $header .= Wire::unsigned(4, $type) . Wire::unsigned(4, 0) . Wire::unsigned(4, $offset)
                . Wire::unsigned(4, $length) . $digest;
            $offset += $length;
        }
        return [$header, implode('', $parts)];
    }

    public static function inspect(string $snapshot, Limits $limits): Header
    {
        self::checkPlatform();
        $size = strlen($snapshot);
        if ($size > $limits->package()) {
            throw new PackageError(PackageError::LIMIT, 'Package exceeds the size limit.');
        }
        if ($size < self::BASE_SIZE) {
            self::fail('Truncated package header.');
        }
        try {
            $input = new Reader($snapshot);
            if ($input->take(8) !== self::MAGIC || $input->take(4) !== self::VERSION) {
                self::fail('Invalid package magic or unsupported format version.');
            }
            $headerSize = $input->u32();
            $flags = $input->u32();
            $productLength = $input->u16();
            $keyLength = $input->u16();
            $uuid = $input->take(16);
            $runtimeMinimum = self::readVersion($input);
            $runtimeMaximum = self::readVersion($input);
            $phpMinimum = self::readVersion($input);
            $phpMaximum = self::readVersion($input);
            $count = $input->u16();
            if ($flags !== 0 || $count < count(Section::REQUIRED) || $count > Limits::MAX_SECTIONS
                || $productLength < 1 || $productLength > 64 || $keyLength < 1 || $keyLength > 64
                || $headerSize !== self::headerSize($productLength, $keyLength, $count) || $headerSize > $size) {
                self::fail('Invalid package header fields.');
            }
            $productId = $input->take($productLength);
            $keyId = $input->take($keyLength);
            Identifier::check($productId);
            Identifier::check($keyId);
            Uuid::check($uuid);
            $directory = [];
            $previous = 0;
            $expected = $headerSize;
            for ($index = 0; $index < $count; ++$index) {
                $type = $input->u32();
                $sectionFlags = $input->u32();
                $offset = $input->u32();
                $length = $input->u32();
                $digest = $input->take(32);
                if (!isset(Section::NAMES[$type]) || $type <= $previous || $sectionFlags !== 0 || $offset !== $expected) {
                    self::fail('Invalid or noncontiguous section directory.');
                }
                self::bounds($type, $length, $size - $offset, $limits);
                if ($type === Section::SIGN && ($length !== self::SIGN_SIZE || $digest !== self::ZERO_DIGEST)) {
                    self::fail('Invalid signature section record.');
                }
                $directory[$type] = new DirectoryEntry($type, $offset, $length, $digest);
                $previous = $type;
                $expected += $length;
            }
            self::required($directory);
            if ($input->position() !== $headerSize || $expected !== $size) {
                self::fail('Package has unaccounted data.');
            }
            return new Header($productId, $keyId, $uuid, $runtimeMinimum, $runtimeMaximum, $phpMinimum,
                $phpMaximum, $directory, substr($snapshot, 0, $headerSize));
        } catch (InvalidBytecode $error) {
            self::fail('Truncated or invalid package encoding.');
        }
    }

    /** Deal with authenticated META only. */
    public static function manifest(string $bytes, Header $header): Manifest
    {
        try {
            $reader = new Reader($bytes);
            $tuple = self::tuple($header->runtimeMinimum, $header->runtimeMaximum, $header->phpMinimum, $header->phpMaximum);
            $mirror = self::mirror($header->productId, $header->uuid, $tuple);
            if ($reader->take(strlen($mirror)) !== $mirror) {
                self::fail('Package metadata differs from the signed header.');
            }
            $compiler = self::readVersion($reader);
            $buildId = $reader->string(64);
            if ($reader->u32() !== 0 || $reader->u16() !== count($header->directory)) {
                self::fail('Invalid signed feature flags or section count.');
            }
            foreach (array_keys($header->directory) as $type) {
                if ($reader->u32() !== $type) {
                    self::fail('Package metadata section types differ from the signed directory.');
                }
            }
            $reader->finish();
            return new Manifest($header->productId, $header->uuid,
                new Range($header->runtimeMinimum, $header->runtimeMaximum),
                Range::php($header->phpMinimum, $header->phpMaximum), $compiler, $buildId);
        } catch (InvalidBytecode $error) {
            self::fail('Truncated or noncanonical signed package metadata.');
        }
    }

    private static function checkPlatform(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new PackageError(PackageError::COMPATIBILITY, 'SPB 1.0 requires 64-bit PHP.');
        }
    }

    private static function required(array $parts): void
    {
        foreach (Section::REQUIRED as $type) {
            if (!array_key_exists($type, $parts)) {
                self::fail('A required SPB section is missing.');
            }
        }
    }

    private static function headerSize(int $productLength, int $keyLength, int $count): int
    {
        return self::BASE_SIZE + $productLength + $keyLength + self::RECORD_SIZE * $count;
    }

    private static function bounds(int $type, int $length, int $remaining, Limits $limits): void
    {
        if ($length > $limits->section($type)) {
            throw new PackageError(PackageError::LIMIT, 'Section exceeds its size limit.');
        }
        if ($length < 1 || $length > $remaining) {
            self::fail('A section range lies outside the package.');
        }
    }

    private static function tuple(Version $runtimeMin, Version $runtimeMax, Version $phpMin, Version $phpMax): string
    {
        return self::version($runtimeMin) . self::version($runtimeMax) . self::version($phpMin) . self::version($phpMax);
    }

    private static function mirror(string $productId, string $uuid, string $tuple): string
    {
        return Wire::string($productId) . $uuid . self::VERSION . $tuple;
    }

    private static function version(Version $version): string
    {
        return pack('n*', ...$version->parts());
    }

    private static function readVersion(Reader $input): Version
    {
        return new Version($input->u16(), $input->u16(), $input->u16());
    }

    private static function fail(string $message): void
    {
        throw new PackageError(PackageError::FORMAT, $message);
    }
}
