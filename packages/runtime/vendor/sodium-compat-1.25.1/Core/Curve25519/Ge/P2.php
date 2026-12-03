<?php

if (class_exists('SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_P2', false)) {
    return;
}

/**
 * Class SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_P2
 */
class SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_P2
{
    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $X;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $Y;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $Z;

    /**
     * SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_P2 constructor.
     *
     * @internal You should not use this directly from another application
     *
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $x
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $y
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $z
     */
    public function __construct(
        $x = null,
        $y = null,
        $z = null
    ) {
        if ($x === null) {
            $x = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($x instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 1 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->X = $x;
        if ($y === null) {
            $y = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($y instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 2 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->Y = $y;
        if ($z === null) {
            $z = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($z instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 3 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->Z = $z;
    }
}
