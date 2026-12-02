<?php $port = (int) ($_GET['port'] ?? 0); ?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Cross-origin frames</title></head>
<body>
<h1>Cross-origin host</h1>
<iframe src="http://localhost:<?= $port ?>/cross-child.html?site=cross-site" width="300" height="100"></iframe>
<iframe src="http://127.0.0.1:<?= $port ?>/cross-child.html?site=same-site" width="300" height="100"></iframe>
<iframe src="/frame-child.html" width="300" height="100"></iframe>
</body>
</html>
