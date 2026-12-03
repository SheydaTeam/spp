<?php
declare(strict_types=1);

use Spp\Format\Spb\Keyring;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Version;

const TEST_PRODUCT = 'spp-fixture';
const TEST_KEY = 'test-rfc8032';
const TEST_PUBLIC = 'd75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a';
const TEST_UUID = '00112233-4455-4677-8899-aabbccddeeff';

function testContext(?Version $runtime = null, ?Version $php = null): ReadContext
{
    return new ReadContext(new Keyring(TEST_PRODUCT, [TEST_KEY => hex2bin(TEST_PUBLIC)]),
        $runtime ?? new Version(1, 0, 0), $php);
}
