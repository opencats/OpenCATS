<?php

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// Substitute only the HTTPS transport so the actual geocoder parsing still runs.
class ZipLookupFixtureStream
{
    public $context;
    public static string $url;
    private string $response;

    public function stream_open($path, $mode, $options, &$openedPath)
    {
        self::$url = $path;
        $this->response = json_encode([['address' => [
            'road' => 'A & B <lane>', 'town' => 'São "Town" & Co', 'county' => "D'Angelo <state>\x01"
        ]]], JSON_THROW_ON_ERROR);
        return true;
    }

    public function stream_read($count)
    {
        $chunk = substr($this->response, 0, $count);
        $this->response = substr($this->response, $count);
        return $chunk;
    }

    public function stream_eof() { return $this->response === ''; }
    public function stream_stat() { return []; }
}

class ZipLookupXmlTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGeocodedTextRoundTripsAsXml(): void
    {
        @include_once './config.php';
        $_REQUEST = ['zip' => 'AA1 2BB', 'country' => 'GB'];
        self::assertTrue(stream_wrapper_unregister('https'));
        try
        {
            self::assertTrue(stream_wrapper_register('https', ZipLookupFixtureStream::class));
            ob_start();
            include './ajax/zipLookup.php';
            $response = ob_get_clean();
        }
        finally
        {
            stream_wrapper_restore('https');
        }

        self::assertStringContainsString('postalcode=AA12BB&countrycodes=gb', ZipLookupFixtureStream::$url);
        $xml = simplexml_load_string($response);
        self::assertNotFalse($xml);
        self::assertSame('0', (string) $xml->errorcode);
        self::assertSame('A & B <lane>', (string) $xml->address);
        self::assertSame('São "Town" & Co', (string) $xml->city);
        self::assertSame("D'Angelo <state>\u{FFFD}", (string) $xml->state);
        self::assertCount(5, $xml->children());
    }
}
