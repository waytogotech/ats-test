<?php

namespace App\Services;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\IOFactory;
use RuntimeException;
use Smalot\PdfParser\Parser;

class ResumeTextExtractorService
{
    public function extract(
        string $filePath,
        string $extension
    ): string {
        if (! file_exists($filePath)) {
            throw new RuntimeException(
                'Uploaded resume file was not found.'
            );
        }

        return match ($extension) {
            'pdf' =>
                $this->extractPdf($filePath),

            'docx' =>
                $this->extractDocx($filePath),

            'doc' =>
                $this->extractDoc($filePath),

            default =>
                throw new RuntimeException(
                    'Unsupported resume format.'
                ),
        };
    }

    private function extractPdf(
        string $filePath
    ): string {
        static $parser = null;
        if ($parser === null) {
            $parser = new Parser();
        }

        $document =
            $parser->parseFile(
                $filePath
            );

        return $this->cleanText(
            $document->getText()
        );
    }

   private function extractDocx(
    string $filePath
): string {
    $zip = new \ZipArchive();

    if ($zip->open($filePath) !== true) {
        throw new RuntimeException(
            'Unable to open DOCX resume.'
        );
    }

    try {
        $xml = $zip->getFromName(
            'word/document.xml'
        );

        if ($xml === false || trim($xml) === '') {
            throw new RuntimeException(
                'Invalid DOCX resume structure.'
            );
        }

        $document = new \DOMDocument();

        if (! $document->loadXML(
            $xml,
            LIBXML_NONET |
            LIBXML_NOERROR |
            LIBXML_NOWARNING
        )) {
            throw new RuntimeException(
                'Unable to read DOCX resume content.'
            );
        }

        if ($document->doctype !== null) {
            throw new RuntimeException(
                'Invalid DOCX XML structure.'
            );
        }

        $xpath = new \DOMXPath($document);

        $xpath->registerNamespace(
            'w',
            'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
        );

        $textParts = [];

        $paragraphs = $xpath->query(
            '//w:body//w:p'
        );

        foreach ($paragraphs as $paragraph) {
            $paragraphText = '';

            $nodes = $xpath->query(
                './/w:t | .//w:tab | .//w:br | .//w:cr',
                $paragraph
            );

            foreach ($nodes as $node) {
                switch ($node->localName) {
                    case 't':
                        $paragraphText .=
                            $node->textContent;
                        break;

                    case 'tab':
                        $paragraphText .= ' ';
                        break;

                    case 'br':
                    case 'cr':
                        $paragraphText .= "\n";
                        break;
                }
            }

            if (trim($paragraphText) !== '') {
                $textParts[] = trim(
                    $paragraphText
                );
            }
        }

        return $this->cleanText(
            implode("\n", $textParts)
        );

    } finally {
        $zip->close();
    }
}

    private function extractElementText(
        mixed $element,
        array &$textParts
    ): void {
        if (
            method_exists(
                $element,
                'getText'
            )
        ) {
            $value =
                $element->getText();

            if (
                is_string($value)
                &&
                trim($value) !== ''
            ) {
                $textParts[] =
                    trim($value);
            }
        }

        if (
            $element
            instanceof AbstractContainer
        ) {
            foreach (
                $element->getElements()
                as $childElement
            ) {
                $this->extractElementText(
                    $childElement,
                    $textParts
                );
            }
        }
    }

  private function extractDoc(
    string $filePath
): string {
    $antiwordPath =
        '/home/u390228484/tools/antiword/usr/bin/antiword';

    $antiwordHome =
        '/home/u390228484/tools/antiword/usr/share/antiword';

    if (
        ! is_file($antiwordPath)
        ||
        ! is_executable($antiwordPath)
    ) {
        throw new RuntimeException(
            'DOC resume extraction tool is not available.'
        );
    }

    if (! function_exists('proc_open')) {
        throw new RuntimeException(
            'DOC resume extraction is not supported by the server configuration.'
        );
    }

    $process = new \Symfony\Component\Process\Process(
        [
            $antiwordPath,
            '-m',
            'UTF-8.txt',
            '-w',
            '0',
            $filePath,
        ],
        null,
        [
            'ANTIWORDHOME' => $antiwordHome,
        ]
    );

    $process->setTimeout(15);

    try {
        $process->run();
    } catch (\Throwable $exception) {
        throw new RuntimeException(
            'Unable to process DOC resume.',
            0,
            $exception
        );
    }

    if (! $process->isSuccessful()) {
        throw new RuntimeException(
            'Unable to extract text from DOC resume. Please upload a valid DOC, DOCX or PDF file.'
        );
    }

    $text = $this->cleanText(
        $process->getOutput()
    );

    if (trim($text) === '') {
        throw new RuntimeException(
            'No readable text was found in the DOC resume.'
        );
    }

    return $text;
}

    private function cleanText(
        string $text
    ): string {
        $text =
            str_replace(
                [
                    "\r\n",
                    "\r",
                    "\t",
                ],
                [
                    "\n",
                    "\n",
                    ' ',
                ],
                $text
            );

        $text =
            preg_replace(
                '/[ ]{2,}/',
                ' ',
                $text
            )
            ?? $text;

        $text =
            preg_replace(
                '/\n{3,}/',
                "\n\n",
                $text
            )
            ?? $text;

        return trim($text);
    }
}
