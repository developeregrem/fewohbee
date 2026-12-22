<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Pdf\PdfAssetFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Images and stylesheets of a PDF load only from public web addresses, never from the server's files. */
final class PdfAssetFetcherTest extends TestCase
{
    private ?string $localFile = null;

    protected function tearDown(): void
    {
        if (null !== $this->localFile && is_file($this->localFile)) {
            unlink($this->localFile);
        }
    }

    // Public IP literals avoid DNS lookups; MockHttpClient never sends a real request.
    public function testAPublicImageIsLoaded(): void
    {
        $fetcher = new PdfAssetFetcher(new MockHttpClient(new MockResponse('image-bytes')));

        self::assertSame('image-bytes', $fetcher->fetchDataFromPath('https://93.184.216.34/logo.png'));
    }

    public function testFilesOnTheServerAreNeverRead(): void
    {
        $this->localFile = tempnam(sys_get_temp_dir(), 'pdf-asset-');
        file_put_contents($this->localFile, 'secret');
        $transport = new MockHttpClient(new MockResponse('image-bytes'));
        $fetcher = new PdfAssetFetcher($transport);

        foreach ([$this->localFile, 'file://'.$this->localFile, basename($this->localFile)] as $path) {
            self::assertSame('', $fetcher->fetchDataFromPath($path), $path);
        }
        self::assertSame('', $fetcher->fetchLocalContent($this->localFile, $this->localFile));
        self::assertSame(0, $transport->getRequestsCount());

        // mPDF also passes the reference as written; a local one must not win over the web address.
        self::assertSame('image-bytes', $fetcher->fetchDataFromPath('https://93.184.216.34/logo.png', $this->localFile));
    }

    #[DataProvider('otherSchemes')]
    public function testOtherSchemesAreNeverLoaded(string $path): void
    {
        $transport = new MockHttpClient(new MockResponse('image-bytes'));
        $fetcher = new PdfAssetFetcher($transport);

        self::assertSame('', $fetcher->fetchDataFromPath($path));
        self::assertSame(0, $transport->getRequestsCount());
    }

    /** @return iterable<string, array{string}> */
    public static function otherSchemes(): iterable
    {
        yield 'file' => ['file:///etc/passwd'];
        yield 'phar' => ['phar:///tmp/archive.phar/logo.png'];
        yield 'php stream' => ['php://filter/resource=/etc/passwd'];
        yield 'FTP' => ['ftp://93.184.216.34/logo.png'];
        yield 'absolute path' => ['/etc/passwd'];
        yield 'relative path' => ['../.env'];
    }

    #[DataProvider('internalAddresses')]
    public function testInternalAddressesAreRefusedBeforeTransport(string $url): void
    {
        $transport = new MockHttpClient(new MockResponse('image-bytes'));
        $fetcher = new PdfAssetFetcher($transport);

        self::assertSame('', $fetcher->fetchDataFromPath($url));
        self::assertSame(0, $transport->getRequestsCount());
    }

    /** @return iterable<string, array{string}> */
    public static function internalAddresses(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/logo.png'];
        yield 'local hostname' => ['http://localhost/logo.png'];
        yield 'private network' => ['http://10.0.0.1/logo.png'];
        yield 'private network over https' => ['https://192.168.1.1/logo.png'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'shared address space' => ['http://100.64.0.1/logo.png'];
        yield 'IPv6 loopback' => ['http://[::1]/logo.png'];
        yield 'IPv4 mapped metadata' => ['http://[::ffff:169.254.169.254]/logo.png'];
        yield 'decimal IPv4' => ['http://2130706433/logo.png'];
    }

    public function testTheOperatorCanApproveAServerInTheLocalNetwork(): void
    {
        $fetcher = new PdfAssetFetcher(new MockHttpClient(new MockResponse('image-bytes')), ['192.168.1.20']);

        self::assertSame('image-bytes', $fetcher->fetchDataFromPath('http://192.168.1.20/logo.png'));
    }

    public function testAnInvalidAllowListIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ICS_FEED_ALLOWLIST');

        new PdfAssetFetcher(new MockHttpClient(), ['nas.local']);
    }

    public function testARedirectIntoTheLocalNetworkIsNotFollowed(): void
    {
        $transport = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['Location: http://169.254.169.254/latest/meta-data/'],
                'redirect_url' => 'http://169.254.169.254/latest/meta-data/',
            ]),
            new MockResponse('metadata'),
        ]);
        $fetcher = new PdfAssetFetcher($transport);

        self::assertSame('', $fetcher->fetchDataFromPath('https://93.184.216.34/logo.png'));
        self::assertSame(1, $transport->getRequestsCount());
    }

    public function testFailedOrOversizedResponsesLeaveTheAssetOut(): void
    {
        $fetcher = new PdfAssetFetcher(new MockHttpClient([
            new MockResponse('not found', ['http_code' => 404]),
            new MockResponse(str_repeat('x', PdfAssetFetcher::MAX_RESPONSE_BYTES + 1)),
        ]));

        self::assertSame('', $fetcher->fetchDataFromPath('https://93.184.216.34/missing.png'));
        self::assertSame('', $fetcher->fetchDataFromPath('https://93.184.216.34/huge.png'));
    }

    public function testADocumentLoadsAtMostTheLimitOfRemoteAssets(): void
    {
        $transport = new MockHttpClient(static fn (): MockResponse => new MockResponse('image-bytes'));
        $fetcher = new PdfAssetFetcher($transport);

        for ($i = 0; $i < PdfAssetFetcher::MAX_REMOTE_ASSETS + 3; ++$i) {
            $fetcher->fetchDataFromPath('https://93.184.216.34/logo-'.$i.'.png');
        }

        self::assertSame(PdfAssetFetcher::MAX_REMOTE_ASSETS, $transport->getRequestsCount());
    }

    public function testRequestsBypassProxiesAndKeepTheirTimeLimit(): void
    {
        $response = new MockResponse('image-bytes');
        $fetcher = new PdfAssetFetcher(new MockHttpClient($response));

        $fetcher->fetchDataFromPath('https://93.184.216.34/logo.png');

        $options = $response->getRequestOptions();
        self::assertSame('*', $options['no_proxy']);
        // The guard follows redirects itself; the transport must never follow an unchecked hop.
        self::assertSame(0, $options['max_redirects']);
        self::assertEquals(PdfAssetFetcher::TIMEOUT_SECONDS, $options['timeout']);
        self::assertEquals(PdfAssetFetcher::TIMEOUT_SECONDS, $options['max_duration']);
    }
}
