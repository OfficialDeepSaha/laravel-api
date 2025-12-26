<?php

namespace App\Console\Commands;

use App\Models\Article;
use GuzzleHttp\Client;
use Illuminate\Console\Command;
use Symfony\Component\DomCrawler\Crawler;

class ScrapeBeyondChats extends Command
{
    protected $signature = 'scrape:beyondchats {--limit=5}';
    protected $description = 'Scrape the 5 oldest articles from the last page of BeyondChats blogs';

    public function handle(): int
    {
        $base = 'https://beyondchats.com';
        $listUrl = $base . '/blogs/';
        $client = new Client([
            'timeout' => 20,
            'verify' => false,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ],
        ]);

        // 1) Find the last page number
        $this->info('Fetching blog index to determine last page...');
        $resp = $client->get($listUrl);
        $crawler = new Crawler((string) $resp->getBody());

        $maxPage = 1;
        $crawler->filter('a')->each(function (Crawler $a) use (&$maxPage) {
            $href = $a->attr('href') ?? '';
            if (preg_match('#/blogs/(page|page/)*/?(\d+)/#', $href, $m)) {
                $maxPage = max($maxPage, (int) end($m));
            }
            $text = trim($a->text(''));
            if (ctype_digit($text)) {
                $maxPage = max($maxPage, (int) $text);
            }
        });
        $this->info("Detected last page: $maxPage");

        $lastPageUrl = rtrim($listUrl, '/') . '/page/' . $maxPage . '/';
        $this->info("Fetching last page: $lastPageUrl");
        $resp = $client->get($lastPageUrl);
        $crawler = new Crawler((string) $resp->getBody());

        // 2) Extract article links from last page
        $links = [];
        $crawler->filter('article a, .post a, .entry-title a')->each(function (Crawler $a) use (&$links) {
            $href = $a->attr('href');
            if ($href && strpos($href, 'beyondchats.com') !== false && !in_array($href, $links, true)) {
                // Heuristic: likely a post link (contains date or /blogs/)
                if (preg_match('#/(\d{4}/\d{2}/\d{2})|/blogs/#', $href)) {
                    $links[] = $href;
                }
            }
        });
        // Fallback: any distinct links under article cards
        $links = array_values(array_unique($links));
        if (count($links) === 0) {
            $crawler->filter('a')->each(function (Crawler $a) use (&$links) {
                $href = $a->attr('href');
                if ($href && strpos($href, '/blogs/') !== false && !in_array($href, $links, true)) {
                    $links[] = $href;
                }
            });
        }

        $limit = (int) $this->option('limit');

        $virtualAgentFeedItems = $this->fetchRssFeedItems($client, 'https://beyondchats.com/blogs/tag/virtual-agents/feed/');
        if (!empty($virtualAgentFeedItems)) {
            $targets = [];
            foreach ($virtualAgentFeedItems as $item) {
                $link = $item['link'] ?? null;
                if (!$link) {
                    continue;
                }
                $targets[] = ['url' => $link, 'rss' => $item];
                if (count($targets) >= $limit) {
                    break;
                }
            }
        } else {
            $expanded = $this->expandLinksToArticles($client, $links, $limit);
            $targets = array_slice($expanded, -$limit); // fallback: oldest on the page
        }

        if (empty($targets)) {
            $this->warn('No article links detected on last page.');
            return self::SUCCESS;
        }

        // 3) Scrape each article page and store
        foreach ($targets as $url) {
            try {
                $articleUrl = is_array($url) ? $url['url'] : $url;
                $this->info("Scraping: $articleUrl");

                if (Article::where('source_url', $articleUrl)->exists()) {
                    $this->line('Already exists, skipping.');
                    continue;
                }

                if (is_array($url) && isset($url['rss'])) {
                    [$title, $contentHtml, $plain, $summary] = $this->buildFromRssItem($url['rss'], $client, $articleUrl);
                } else {
                    [$title, $contentHtml, $plain, $summary] = $this->scrapeArticle($client, $articleUrl);
                }

                Article::create([
                    'source_url' => $articleUrl,
                    'title' => $title,
                    'summary' => $summary,
                    'content_html' => $contentHtml,
                    'content_text' => $plain,
                    'updated' => false,
                ]);
                $this->info('Stored: ' . $title);
            } catch (\Throwable $e) {
                $this->error('Failed: ' . $url . ' - ' . $e->getMessage());
            }
        }

        $this->info('Scrape complete.');
        return self::SUCCESS;
    }

    /**
     * Expand tag/category links into concrete article URLs using rss2json feeds.
     */
    private function expandLinksToArticles(Client $client, array $links, int $limit): array
    {
        $articles = [];
        $seen = [];

        foreach ($links as $href) {
            $href = rtrim($href, '/');
            $path = parse_url($href, PHP_URL_PATH) ?: '';
            $isTag = str_contains($path, '/blogs/tag/');

            if ($isTag) {
                $feedItems = $this->fetchRssFeedItems($client, $href . '/feed/');
                foreach ($feedItems as $item) {
                    $link = $item['link'] ?? null;
                    if (!$link || isset($seen[$link])) {
                        continue;
                    }
                    $articles[] = ['url' => $link, 'rss' => $item];
                    $seen[$link] = true;
                    if (count($articles) >= $limit) {
                        return $articles;
                    }
                }
            } else {
                if (!$href || isset($seen[$href])) {
                    continue;
                }
                $articles[] = $href;
                $seen[$href] = true;
                if (count($articles) >= $limit) {
                    return $articles;
                }
            }
        }

        if (empty($articles)) {
            $fallback = $this->fetchRssFeedItems($client, 'https://beyondchats.com/blogs/feed/');
            foreach ($fallback as $item) {
                $link = $item['link'] ?? null;
                if (!$link || isset($seen[$link])) {
                    continue;
                }
                $articles[] = ['url' => $link, 'rss' => $item];
                $seen[$link] = true;
                if (count($articles) >= $limit) {
                    break;
                }
            }
        }

        return $articles;
    }

    private function fetchRssFeedItems(Client $client, string $feedUrl): array
    {
        $rssApiUrl = 'https://api.rss2json.com/v1/api.json?rss_url=' . urlencode($feedUrl);
        try {
            $this->info("Fetching RSS feed via rss2json: $rssApiUrl");
            $resp = $client->get($rssApiUrl, ['headers' => ['Accept' => 'application/json']]);
            $payload = json_decode((string) $resp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $items = $payload['items'] ?? [];
            $this->info('RSS items loaded: ' . count($items));
            return $items;
        } catch (\Throwable $e) {
            $this->warn('Unable to load RSS feed (' . $feedUrl . '): ' . $e->getMessage());
            return [];
        }
    }

    private function buildFromRssItem(array $item, Client $client, string $url): array
    {
        $title = trim($item['title'] ?? '') ?: (parse_url($url, PHP_URL_PATH) ?? 'Untitled');
        $contentHtml = $item['content'] ?? $item['content:encoded'] ?? $item['description'] ?? '';
        $plain = $this->normalizePlainText($contentHtml);

        if ($contentHtml === '' || $plain === '') {
            $this->line('RSS content incomplete, falling back to HTML scrape.');
            return $this->scrapeArticle($client, $url, $title);
        }

        $summarySource = $item['description'] ?? null;
        $summary = $summarySource
            ? $this->buildSummary($this->normalizePlainText($summarySource))
            : $this->buildSummary($plain);

        return [$title, $contentHtml, $plain, $summary];
    }

    private function scrapeArticle(Client $client, string $url, ?string $fallbackTitle = null): array
    {
        $page = $client->get($url);
        $html = (string) $page->getBody();
        $c = new Crawler($html);

        $title = trim($c->filter('article h1, h1.entry-title, h1')->first()->text(''));
        if ($title === '') {
            $title = $fallbackTitle ?? (parse_url($url, PHP_URL_PATH) ?? 'Untitled');
        }

        $contentNode = $c->filter('article .entry-content, article .post-content, article, main, [role="main"]')->first();
        $contentHtml = $contentNode->count() ? $contentNode->html() : $html;

        $noise = new Crawler('<div>' . $contentHtml . '</div>');
        $noise->filter('nav, header, footer, aside, script, style, noscript, .share, .related, .comments')->each(function (Crawler $n) {
            foreach ($n as $node) {
                $node->parentNode->removeChild($node);
            }
        });
        $contentHtml = $noise->html();

        $plain = $this->normalizePlainText($contentHtml);
        $summary = $this->buildSummary($plain);

        return [$title, $contentHtml, $plain, $summary];
    }

    private function normalizePlainText(string $html): string
    {
        $plain = strip_tags($html);
        $plain = preg_replace('/\s+/', ' ', $plain);
        return trim((string) $plain);
    }

    private function buildSummary(string $text, int $words = 30): string
    {
        $parts = preg_split('/\s+/', trim($text)) ?: [];
        return trim(implode(' ', array_slice($parts, 0, $words)));
    }
}
