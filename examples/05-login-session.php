<?php

/**
 * 05 - Log in once, then crawl as a logged-in user in the same browser tab
 *      (crawl4ai session_id). The login form is filled with C4A-Script; the next crawl
 *      reuses the tab, so its cookies and state carry over. Note: like crawl4ai, waitFor()
 *      runs before the scripts, so wait inside the script (WAIT) or in the next crawl.
 *
 * Run:      pam examples/05-login-session.php
 * Expected: logged out before (a "Login" link), logged in after (a "Logout" link), and
 *           the authenticated home page shows author profile links that anonymous visitors
 *           do not get.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;
use Pam\Crawl\Page;

$state = static fn (Page $p): string => sprintf('%s, %d external author links',
    $p->first('a[href="/logout"]') !== null ? 'logged in (Logout link)' : 'logged out (Login link)',
    count($p->select('div.quote a[href*="goodreads.com"]')));

// Chrome: Lightpanda does not submit HTML forms (it would stay on the login page)
$renderer = BrowserRenderer::chrome();
try {
    $anonymous = Crawl::url('https://quotes.toscrape.com/')->browser($renderer)->get();
    echo "anonymous tab:   ", $state($anonymous), "\n";

    // 1) open the login page in a named tab and submit the form (any credentials work on this demo site)
    $login = Crawl::url('https://quotes.toscrape.com/login')
        ->browser($renderer)
        ->tab('demo-user')
        ->script(<<<'C4A'
            WAIT `#username` 10
            SET `#username` "demo"
            SET `#password` "demo"
            CLICK `input[type=submit]`
            C4A)                                        // the form posts and redirects to the home page
        ->get();
    echo "after login:     ", $state($login), "  (now at ", $login->finalUrl, ")\n";

    // 2) a later crawl in the same tab is authenticated
    $page = Crawl::url('https://quotes.toscrape.com/page/2/')->browser($renderer)->tab('demo-user')->get();
    echo "same tab, page 2: ", $state($page), "\n";

    $renderer->killSession('demo-user');                // close the tab (crawl4ai kill_session)
} finally {
    $renderer->close();
}
