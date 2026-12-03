<?php

if (class_exists('SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Precomp', false)) {
    return;
}

/**
 * Class SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Precomp
 */
class SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Precomp
{
    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $yplusx;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $yminusx;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $xy2d;

    /**
     * SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Precomp constructor.
     *
     * @internal You should not use this directly from another application
     *
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe $yplusx
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe $yminusx
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe $xy2d
     */
    public function __construct(
        $yplusx = null,
        $yminusx = null,
        $xy2d = null
    ) {
        if ($yplusx === null) {
            $yplusx = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($yplusx instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 1 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->yplusx = $yplusx;
        if ($yminusx === null) {
            $yminusx = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($yminusx instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 2 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->yminusx = $yminusx;
        if ($xy2d === null) {
            $xy2d = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($xy2d instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 3 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->xy2d = $xy2d;
    }
}
