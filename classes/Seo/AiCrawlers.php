<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * The crawlers of AI assistants and answer engines, by the user agent token their robots.txt
 * group uses, and what letting them in brings.
 */
final class AiCrawlers
{
    public const LIST = [
        'GPTBot' => 'OpenAI: collects pages to train its models.',
        'OAI-SearchBot' => 'OpenAI: indexes pages for the ChatGPT search results.',
        'ChatGPT-User' => 'OpenAI: fetches a page when a ChatGPT user asks about it.',
        'ClaudeBot' => 'Anthropic: collects pages to train its models.',
        'Claude-SearchBot' => 'Anthropic: indexes pages for the search results of Claude.',
        'Claude-User' => 'Anthropic: fetches a page when a Claude user asks about it.',
        'PerplexityBot' => 'Perplexity: indexes pages for its answers.',
        'Perplexity-User' => 'Perplexity: fetches a page when a user asks about it.',
        'Google-Extended' => 'Google: use of the pages by Gemini and its AI models (Google Search itself is Googlebot).',
        'Applebot-Extended' => 'Apple: use of the pages by Apple Intelligence (Siri and Spotlight are Applebot).',
        'CCBot' => 'Common Crawl: open web archive many AI models are trained on.',
        'Meta-ExternalAgent' => 'Meta: collects pages for its AI models.',
        'Amazonbot' => 'Amazon: pages for Alexa and its AI answers.',
        'Bytespider' => 'ByteDance: collects pages for its AI models.',
    ];
}
