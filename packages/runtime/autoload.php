<?php
declare(strict_types=1);

require_once __DIR__ . '/../format/autoload.php';
require_once __DIR__ . '/src/Crypto/PurePhpEd25519.php';
require_once __DIR__ . '/src/PackageFile.php';
require_once __DIR__ . '/src/RuntimeError.php';
require_once __DIR__ . '/src/ExecutionLimits.php';
require_once __DIR__ . '/src/NativeDispatcher.php';
require_once __DIR__ . '/src/ModuleConfig.php';
require_once __DIR__ . '/src/VM/State.php';
require_once __DIR__ . '/src/VM/WeakValue.php';
require_once __DIR__ . '/src/VM/Value.php';
require_once __DIR__ . '/src/VM/Machine.php';
require_once __DIR__ . '/src/Runtime.php';
require_once __DIR__ . '/src/Bridge/WordPressDispatcher.php';
require_once __DIR__ . '/src/ArtifactLoader.php';
