<?php
declare(strict_types=1);

// The upstream detached verifier uses this flag only for public-data multiplication.
if (!class_exists('SppSodium1251_VerificationState', false)) {
    final class SppSodium1251_VerificationState
    {
        public static bool $fastMult = false;
    }
}
