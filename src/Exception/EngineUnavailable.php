<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Exception;

/** The requested browser engine is not installed or failed to start. */
final class EngineUnavailable extends BrowserRenderException
{
}
