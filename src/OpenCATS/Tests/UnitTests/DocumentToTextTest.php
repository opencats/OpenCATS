<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once LEGACY_ROOT . '/constants.php';
require_once LEGACY_ROOT . '/lib/DocumentToText.php';

class DocumentToTextTest extends TestCase
{
    public static function antiwordMaps(): array
    {
        return array(
            'UTF-8' => array('UTF-8.txt', 'Nicolás Peña', 'Nicolás Peña'),
            'Latin-1 bytes that are also valid UTF-8' => array('8859-1.txt', "CAF\xC9\xA0:", "CAFÉ\u{00A0}:"),
        );
    }

    #[DataProvider('antiwordMaps')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDocUsesTheConfiguredAntiwordMap(string $map, string $output, string $expected): void
    {
        if (PHP_OS_FAMILY === 'Windows')
        {
            self::markTestSkipped('This converter fixture uses a POSIX shell.');
        }

        $fixture = tempnam(sys_get_temp_dir(), 'opencats-antiword-');
        try
        {
            $octal = implode('', array_map(static fn($byte) => sprintf('\\%03o', ord($byte)), str_split($output)));
            self::assertNotFalse(file_put_contents($fixture, "#!/bin/sh\nprintf '%b\\n' '$octal'\n"));
            self::assertTrue(chmod($fixture, 0700));
            define('ANTIWORD_PATH', $fixture);
            define('ANTIWORD_MAP', $map);

            $converter = new DocumentToText();
            self::assertTrue($converter->convert($fixture, DOCUMENT_TYPE_DOC));
            self::assertSame($expected, $converter->getString());
            self::assertSame(array($expected), $converter->getArray());
        }
        finally
        {
            unlink($fixture);
        }
    }

    public static function zipDocuments(): array
    {
        return array(
            'DOCX' => array(DOCUMENT_TYPE_DOCX, 'word/document.xml'),
            'ODT' => array(DOCUMENT_TYPE_ODT, 'content.xml'),
        );
    }

    #[DataProvider('zipDocuments')]
    public function testZipDocumentWithoutEncodingDeclarationKeepsUnicode(int $type, string $entry): void
    {
        $archive = tempnam(sys_get_temp_dir(), 'opencats-document-');
        try
        {
            $expected = 'Nicolás Peña – 中文';
            $zip = new ZipArchive();
            self::assertTrue($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            self::assertTrue($zip->addFromString($entry, '<document>' . $expected . '</document>'));
            self::assertTrue($zip->close());

            $converter = new DocumentToText();
            self::assertTrue($converter->convert($archive, $type));
            self::assertSame($expected, trim($converter->getString()));
        }
        finally
        {
            unlink($archive);
        }
    }
}
