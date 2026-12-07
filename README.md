# astrx/module-websearch

Clear-web search page backed by the astrx-suite web search engine — the **Clear-web search** module of [AstrX](https://github.com/Vxmdzhb/astrx).

![Clear-web results, on the Search page](docs/screenshot.png)

- Module key: `websearch` (switch it on in the site's `resources/config/Modules.config.php`)
- Pages: `web_search`, `web_prefs`, `web_submit`, `web_explore`, `admin_websearch`
- Requires: `astrx/auth`, `astrx/cms`, `astrx/config`, `astrx/csrf`, `astrx/http`, `astrx/i18n`, `astrx/kernel`, `astrx/module`, `astrx/module-search`, `astrx/pagination`, `astrx/result`, `astrx/routing`, `astrx/session`, `astrx/template`

It adds a **Web** tab to the site's Search page
([module-search](https://github.com/Vxmdzhb/module-search)), which shows
the clear-web engine (`websearch`) from [astrx-suite](https://github.com/Vxmdzhb/astrx-suite):
`/search?source=web&q=…`. The module's own page sits behind the tab's
"More options" link, and the navbar highlights Search there too (the
manifest's `nav_section`). Its own navbar link is off by default; Admin →
Navbar switches it on.

Around the results:

- **Cached** and **Site** under each result: the page's crawled text, read
  without contacting the site, and what the index knows about the site
  (pages, crawl dates, languages, page quality, best pages, who links to it).
- **Search preferences** (members): boost, lower, block or pin a site in
  every web search they make, and their own **lenses**, named rule lists
  picked on the web search page (`boost`, `lower`, `block`, `pin`, `only`
  and a host, one per line). Admins keep lenses for everyone in
  **Admin → Web search**; the module starts with a "Small web" lens.
- **Submit a site** (members): suggest a site; an admin approves it in
  Admin → Web search and the engine adds it to the crawler's seed file
  (websearch `serve --seed-inbox`).
- **Explore**: a random handful of small, clean sites from the index.

Rules become the engine's own query operators (`boost:`, `penalize:`,
`-site:`, `pin:`, `site:`), checked host by host before use.

It ships its own templates, catalogs (en, it), default configuration and SQL in
`resources/`; the site overrides any of them from its own `resources/`.

AstrX isn't on Packagist and doesn't tag versions: you install from each
repository's `main`, and your `composer.lock` pins the exact commit. Tell
Composer where to find the package and the AstrX packages it depends on:

```json
{
    "minimum-stability": "dev",
    "prefer-stable": true,
    "repositories": [
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module-websearch" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/result" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/support" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/config" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/auth" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/api" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/http" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/i18n" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/session" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/kernel" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/routing" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/template" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/captcha" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/csrf" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/error-handler" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/identicon" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/image" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/mail" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/injector" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/pagination" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/cms" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module-search" }
    ]
}
```

Then:

```sh
composer require astrx/module-websearch:dev-main
```

After that, list `AstrX\WebSearch\WebSearchModule::class` in the
site's `ApplicationModules::INSTALLED` and run the installer to create its
tables. See [modules](https://github.com/Vxmdzhb/astrx/blob/main/docs/MODULES.md).

Issues and pull requests are welcome here. [AstrX](https://github.com/Vxmdzhb/astrx)
is the site that puts all the packages together.

## License

Released under the [Do Whatever License](LICENSE), with a code of conduct
in the same spirit: [CODE_OF_CONDUCT](CODE_OF_CONDUCT).
