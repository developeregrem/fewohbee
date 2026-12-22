<?php

declare(strict_types=1);

namespace App\Service\Pdf;

use App\Service\Network\UserUrlNetworkGuard;
use Mpdf\AssetFetcher;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Loads the images and stylesheets mPDF finds in a document. Template and correspondence text is
 * written by users, so its references are untrusted: files on the server are never read, and web
 * addresses pass the same network boundary as iCal feeds. Uploaded template images need neither,
 * TemplatesService embeds them as data: URIs before rendering.
 *
 * An unloadable asset yields an empty string; mPDF then leaves the image or stylesheet out, as it
 * always did for a missing file. One instance serves one document (see MpdfService), which keeps
 * a slow or crowded template from stalling the PDF.
 */
final class PdfAssetFetcher extends AssetFetcher
{
    public const MAX_RESPONSE_BYTES = 5 * 1024 * 1024;
    public const MAX_REDIRECTS = 2;
    public const MAX_REMOTE_ASSETS = 20;
    public const TIMEOUT_SECONDS = 5;

    private readonly HttpClientInterface $httpClient;
    private int $remoteRequests = 0;

    /**
     * mPDF's own fetcher needs the Mpdf instance for local paths and its curl client; this one
     * uses neither, so the parent constructor is deliberately not called.
     *
     * @param list<string> $allowList Operator-controlled IP addresses or CIDR subnets (ICS_FEED_ALLOWLIST)
     */
    public function __construct(HttpClientInterface $httpClient, array $allowList = [])
    {
        $this->httpClient = UserUrlNetworkGuard::wrap($httpClient, $allowList);
    }

    /**
     * @param string      $path        The reference as mPDF resolved it against its base path
     * @param string|null $originalSrc The reference as written in the HTML
     */
    public function fetchDataFromPath($path, $originalSrc = null): string
    {
        // Paths, file:// and every other stream would read the server's own files.
        $scheme = strtolower((string) parse_url((string) $path, PHP_URL_SCHEME));
        if ('http' !== $scheme && 'https' !== $scheme) {
            return '';
        }

        return $this->fetchRemoteContent($path);
    }

    /**
     * @param string      $path
     * @param string|null $originalSrc
     */
    public function fetchLocalContent($path, $originalSrc): string
    {
        return '';
    }

    /** @param string $path */
    public function fetchRemoteContent($path): string
    {
        if ($this->remoteRequests >= self::MAX_REMOTE_ASSETS) {
            return '';
        }
        ++$this->remoteRequests;

        try {
            $response = $this->httpClient->request('GET', (string) $path, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                // The network guard follows redirects itself and checks every hop.
                'max_redirects' => self::MAX_REDIRECTS,
                // A proxy can resolve a different destination outside the network guard.
                'no_proxy' => '*',
            ]);
            if (200 !== $response->getStatusCode()) {
                return '';
            }

            $content = '';
            foreach ($this->httpClient->stream($response, self::TIMEOUT_SECONDS) as $chunk) {
                if ($chunk->isTimeout()) {
                    $response->cancel();

                    return '';
                }

                $content .= $chunk->getContent();
                if (strlen($content) > self::MAX_RESPONSE_BYTES) {
                    $response->cancel();

                    return '';
                }
            }

            return $content;
        } catch (ExceptionInterface) {
            return '';
        }
    }
}
