# Building an "AI readers" page from web server logs

A brief for rebuilding, on another site, the page added to the Polished CRM in December 2026.
Written to be handed to Claude as a starting point. The reference implementation is
`crm/crawlers.php` and `crm/inc/crawlers.php`.

## What it is for

A client asks "has our AI visibility improved since the new site?" and there is no analytics on
the site, so there is nothing to answer with. The web server's access logs are the one record that
exists whether or not anybody set anything up. They name every visitor, including every AI system,
and nobody has to have planned ahead for them to be there.

The page turns those logs into three counts per month, which bots, which pages, and which pages
were asked for and not found.

## The one distinction that matters

Most writing about this lumps all AI traffic together. It should not be.

| Kind | Agents | What it means |
|---|---|---|
| **Fetch** | `ChatGPT-User`, `OAI-SearchBot`, `Claude-User`, `Claude-SearchBot`, `Perplexity-User`, `DuckAssistBot`, `MistralAI-User` | An assistant opened the page **because a person asked it something just then**. A human being was shown something from the site. |
| **Crawler** | `GPTBot`, `ClaudeBot`, `PerplexityBot`, `Bytespider`, `CCBot`, `Google-Extended`, `Applebot`, `meta-externalagent`, `Amazonbot`, `cohere-ai`, `YouBot`, `Diffbot` | An AI company reading the site to index or train on. Necessary first step, but nobody saw anything. |
| **Search** | `Googlebot`, `bingbot`, `DuckDuckBot` | Not AI. Count it anyway, for a sense of scale. |

Fetches are the answer to the client's question. Crawls are the precondition. Reporting one
number for "AI traffic" hides the difference and is the main way these reports mislead.

**Matching order matters.** `Claude-User` contains neither more nor less than `ClaudeBot` as a
substring test, but a user agent can contain both. Put every fetch agent before every crawler
agent in the match list and take the first hit, or user-triggered visits get filed as crawls.

## Finding the logs

This is where the time goes. Do not guess twice.

**Build the diagnostic first.** Before writing the parser, write the "no logs found" state so that
it lists every folder it tried, whether it exists, whether PHP may read it, and the first 40
entries in it. Deploy that, look at it, and read the real path off the page. Two deploys beats
four rounds of guessing, and the diagnostic stays useful when the host changes something.

On SiteGround the layout is:

```
/home/customer/www/<domain>/logs/<domain>-YYYY-MM-DD.gz
/home/customer/www/<domain>/public_html/
```

Three traps in that one line:

- **One logs folder per domain.** A CRM on a subdomain and the website are separate accounts'
  worth of logs under the same home. Pick up both, then label every file with the site it came
  from, or staff using the CRM get counted as website visitors.
- **The files are named after the domain, not "access".** A glob for `*access*` finds nothing.
  Take everything in the folder and exclude what is plainly not a hit log: `error`, `php_error`,
  `ssl_request`, `webstat`, and anything zero bytes.
- **They are gzipped.** Yesterday's log is already `.gz`. Read with `gzopen`/`gzgets`, falling
  back to `fopen`/`fgets`, or you see only today.

## Parsing

Combined log format. One regex does it:

```php
'~^(\S+).*?\[([^\]]+)\]\s+"(\S+)\s+(\S+)[^"]*"\s+(\d{3})\s+(\S+)\s+"[^"]*"\s+"([^"]*)"~'
```

Capturing host, timestamp, method, path, status, size, user agent. Parse the timestamp with
`d/M/Y:H:i:s P`. Return null on anything that does not match and skip it — logs contain junk,
and a parser that throws on the first odd line reports nothing.

Stream line by line with a generator and cap the total lines read. A busy site's month is
millions of lines and the page has to render inside a request.

## What to count, and what to leave out

- **Strip the query string** before counting a path, or one page becomes twenty rows.
- **Leave out things that are not pages.** `robots.txt`, `sitemap.xml`, images, CSS, JS, fonts.
  On the real run `/robots.txt` was the second "most visited page" with 598 hits. Nobody was
  shown robots.txt. It crowds out the content and flatters the totals.
- **Split out status >= 400 into its own list.** This turned out to be the most valuable thing on
  the page. An AI reader asking for a page and getting an error is an appearance thrown away. On
  the real run it found 167 requests in 30 days for `/news`, `/news/` and `/enquiry` — addresses
  from the previous site that assistants still held, 404ing for over a year. Three redirect rules
  fixed it. **Expect to find this on any site that has been migrated.**

## Reading the numbers honestly

Four ways these reports lie, and what to do:

1. **Logs are kept ~30 days.** There is usually no "before". Say so plainly rather than
   presenting a rolling window as a trend since launch. If the client wants history, the fix is
   to start snapshotting monthly totals into a database now — the logs will not wait.
2. **Months are not equal.** A window of 9 Nov–8 Dec gives you 22 days of November and 8 of
   December. Comparing the raw totals shows a collapse that is not there. Normalise per day, and
   note that the current day is partial.
3. **One crawler can be most of your "AI traffic".** On the real run Bytespider (ByteDance) was
   1,703 of 2,570 AI crawler visits — 66%. It is aggressive, it ignores robots.txt, and it feeds
   nothing a UK customer would ever see. Report it, but say what the number looks like without it.
4. **Concentration matters more than the total.** 93% of the real site's assistant fetches were
   ChatGPT. "We are visible in AI" actually meant "we are visible in ChatGPT". That is a
   different, more useful, and more fragile fact.

And the limit to state every time: a fetch means an assistant read the page while answering
somebody. It does not mean that person clicked through, enquired, or even saw the brand named.
Logs cannot tell you that. Analytics and Search Console can, going forward.

## How to build it

1. **Engine separate from page.** All counting in an include with no HTML and no superglobals;
   the page is markup over its return values. The engine is then testable without a web server,
   which matters because you cannot iterate against the real logs — they are only on the server.
2. **Test against synthetic logs.** Write out a log file with known contents: a few bots, a real
   browser, a line of rubbish, a 404, a gzipped rotation, two domains. Assert the counts. This is
   the whole test strategy and it catches nearly everything.
3. **Ship the empty state first**, as above.
4. **Admin-only.** It exposes server paths and directory listings.

## Reusing it elsewhere

Portable as-is: the bot list, the parser, the fetch/crawler/search split, the asset and 404
filtering, the honesty notes.

Needs changing per host: the log paths and filename conventions. cPanel hosts often use
`~/access-logs/<domain>`; nginx commonly `/var/log/nginx/`; managed platforms (Vercel, Netlify,
Cloudflare) may not give raw logs at all, in which case this approach does not apply and the
answer is their own analytics.

Keep the bot list current. New agents appear every few months — check each provider's published
crawler documentation rather than trusting a list this old.
