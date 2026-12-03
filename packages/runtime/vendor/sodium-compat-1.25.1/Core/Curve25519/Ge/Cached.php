<?php


if (class_exists('SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Cached', false)) {
    return;
}
/**
 * Class SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Cached
 */
class SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Cached
{
    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $YplusX;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $YminusX;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $Z;

    /**
     * @var SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe
     */
    public $T2d;

    /**
     * SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Ge_Cached constructor.
     *
     * @internal You should not use this directly from another application
     *
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $YplusX
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $YminusX
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $Z
     * @param SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe|null $T2d
     */
    public function __construct(
        $YplusX = null,
        $YminusX = null,
        $Z = null,
        $T2d = null
    ) {
        if ($YplusX === null) {
            $YplusX = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($YplusX instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 1 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->YplusX = $YplusX;
        if ($YminusX === null) {
            $YminusX = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($YminusX instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 2 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->YminusX = $YminusX;
        if ($Z === null) {
            $Z = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($Z instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 3 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->Z = $Z;
        if ($T2d === null) {
            $T2d = new SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe();
        }
        if (!($T2d instanceof SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe)) {
            throw new TypeError('Argument 4 must be an instance of SppSodium1251_ParagonIE_Sodium_Core_Curve25519_Fe');
        }
        $this->T2d = $T2d;
    }
}
