<?php
declare(strict_types=1);

namespace Hip\Http\Controller;

use Hip\Content\ContentRepository;
use Hip\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ContentController
{
    /** @param list<string> $locales first entry is the default */
    public function __construct(private ContentRepository $content, private array $locales) {}

    public function show(Request $request, Response $response): Response
    {
        $locale = $request->getQueryParams()['locale'] ?? $this->locales[0];
        if (!is_string($locale) || !in_array($locale, $this->locales, true)) {
            return Json::error($response, 'The selected locale is invalid.', 422, ['locale' => ['The selected locale is invalid.']]);
        }

        $etag = '"' . md5($this->content->fingerprint() . '|' . $locale) . '"';
        if ($request->getHeaderLine('If-None-Match') === $etag) {
            return $response->withStatus(304)->withHeader('ETag', $etag);
        }

        return Json::send($response, $this->content->payload($locale, $this->locales[0], $etag))
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'private, no-cache'); // always revalidate; it is per-login content
    }
}
