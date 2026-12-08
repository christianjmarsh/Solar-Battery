# traderun.au agent-readiness fixes

traderun.au is a WordPress (Elementor + SEOPress + LiteSpeed Cache) site on Hostinger
(`/home/u710637491/domains/traderun.au/public_html`). Nothing here is deployed yet.

| File here | Goes to on the server | Fixes |
| --- | --- | --- |
| `wp-content/mu-plugins/traderun-agent-ready.php` | same path under `public_html` | MCP Server Card + read-only MCP endpoint at `/mcp`, `/llms.txt`, Markdown for `Accept: text/markdown`, Organization/WebPage/Service JSON-LD with `sameAs`, footer `tel:`/`mailto:` links, one `<h1>` per page, homepage `lastmod` bump |
| `robots.txt` | `public_html/robots.txt` (replaces the 2-line file) | Content-Signal, Sitemap |
| `htaccess-snippet.txt` | top of `public_html/.htaccess` | stops LiteSpeed Cache serving cached HTML to Markdown requests |

## Before deploying

Fill in `TRADERUN_AR_BUSINESS` at the top of the plugin (phone and/or email, social
profile URLs for `sameAs`, contact page URL), or enter them in SEOPress > Social Networks,
which the plugin reads as a fallback. Without a phone or email the contact check stays red.

## After deploying

1. LiteSpeed Cache > Purge All.
2. Check: `curl https://traderun.au/llms.txt`, `curl https://traderun.au/.well-known/mcp/server-card.json`,
   `curl -H 'Accept: text/markdown' https://traderun.au/`, `curl https://traderun.au/robots.txt`.
3. Re-run the agent readiness scan.
4. Long-term: in Elementor set the homepage hero heading's HTML Tag to H1 (the plugin only
   promotes the first heading when a page has none).
