<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Exception;

/** The engine cannot do what the request needs (e.g. Lightpanda screenshots): fall back to Chrome. */
final class Unsupported extends BrowserRenderException
{
}
