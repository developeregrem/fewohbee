<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\CustomFontManager;
use App\Service\MpdfService;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** The PDFs MpdfService creates load images only through the guarded asset fetcher. */
final class MpdfServiceTest extends TestCase
{
    private string $directory;
    private string $image;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/fewohbee-mpdf-assets-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0o775, true);
        // A JPEG: mPDF only takes a PNG with alpha channel this small as a data: URI.
        $this->image = $this->directory.'/server-image.jpg';
        $gd = imagecreatetruecolor(4, 4);
        imagejpeg($gd, $this->image);
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->directory);
    }

    public function testAnImageFileOnTheServerStaysOutOfThePdf(): void
    {
        $transport = new MockHttpClient();

        foreach ([
            '<img src="'.$this->image.'">',
            '<img src="file://'.$this->image.'">',
            '<div style="background-image: url('.$this->image.'); width: 20mm; height: 20mm">x</div>',
        ] as $html) {
            self::assertStringNotContainsString('/Subtype /Image', $this->render($html, $transport), $html);
        }
        self::assertSame(0, $transport->getRequestsCount());
    }

    public function testAnImageFromTheLocalNetworkIsNotRequested(): void
    {
        $transport = new MockHttpClient(new MockResponse((string) file_get_contents($this->image)));

        $pdf = $this->render('<img src="http://169.254.169.254/logo.jpg">', $transport);

        self::assertStringNotContainsString('/Subtype /Image', $pdf);
        self::assertSame(0, $transport->getRequestsCount());
    }

    public function testAnImageFromAPublicAddressStillAppears(): void
    {
        $transport = new MockHttpClient(new MockResponse((string) file_get_contents($this->image)));

        $pdf = $this->render('<img src="https://93.184.216.34/logo.jpg">', $transport);

        self::assertStringContainsString('/Subtype /Image', $pdf);
        self::assertSame(1, $transport->getRequestsCount());
    }

    private function render(string $html, MockHttpClient $transport): string
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://tenant.example/'));
        $fonts = new CustomFontManager(
            new Filesystem(new InMemoryFilesystemAdapter()),
            $this->directory.'/fonts',
            $this->directory.'/fonts/analysis-cache',
            $this->createStub(LoggerInterface::class),
        );

        $mpdf = new MpdfService($requestStack, $fonts, $this->directory.'/mpdf', 'de', $transport)->getMpdf();
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }
}
