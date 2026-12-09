<?php

declare(strict_types=1);

// guarded.html: a public URL that redirects to the address given in ?to=
header('Location: '.(string) ($_GET['to'] ?? '/'), true, 302);
