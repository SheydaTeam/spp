<?php
declare(strict_types=1);

namespace Spp\Fixture\PhaseOne;

function values(bool $flag): array
{
    if ($flag) {
        $index = 1;
        $label = 'yes';
    } else {
        $index = 1;
        $label = 'no';
    }
    $data = [null, ["\x00\xff", true], false];
    $read = $data[$index];
    $integer = (2 + 3) * 4 - -2;
    $ignored = ignore($label);
    return [
        $label,
        $read,
        $data[0] === null,
        $integer,
        'prefix:' . $read[0],
        $data === [null, ["\x00\xff", true], false],
        $ignored,
        1 === true,
        -9223372036854775807 - 1,
        !$flag,
        1 !== true,
        $data !== [null, ["\x00\xff", true], false],
    ];
}

function ignore(string $value): void
{
    if ($value === '') {
        return;
    }
}
