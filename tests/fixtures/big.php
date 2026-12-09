<?php

declare(strict_types=1);

// GuardedNetworkTest: ?mb= mebibytes of PNG-typed filler
header('Content-Type: image/png');
$chunk = str_repeat("\0", 1024 * 1024);
for ($i = 0, $n = max(0, min(64, (int) ($_GET['mb'] ?? 1))); $i < $n; $i++) {
    echo $chunk;
}
