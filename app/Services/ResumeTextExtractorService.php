<?php
namespace App\Services;

use RuntimeException;
use Smalot\PdfParser\Parser;

class ResumeTextExtractorService
{
    public function extract(string $filePath, string $extension): string
    {
        if (!is_file($filePath)) throw new RuntimeException('Uploaded resume file was not found.');
        return match (strtolower($extension)) {
            'pdf' => $this->extractPdf($filePath),
            'docx' => $this->extractDocx($filePath),
            'doc' => $this->extractDoc($filePath),
            default => throw new RuntimeException('Unsupported resume format.'),
        };
    }

    private function extractPdf(string $filePath): string
    {
        // Optional Poppler: reading order is generally better for column layouts.
        if (function_exists('proc_open') && class_exists(\Symfony\Component\Process\Process::class)) {
            try {
                $process = new \Symfony\Component\Process\Process(['pdftotext', '-enc', 'UTF-8', $filePath, '-']);
                $process->setTimeout(15);
                $process->run();
                if ($process->isSuccessful() && trim($process->getOutput()) !== '') return $this->cleanText($process->getOutput());
            } catch (\Throwable $exception) { /* Preserve existing shared-hosting fallback. */ }
        }
        static $parser = null;
        $parser ??= new Parser();
        return $this->cleanText($parser->parseFile($filePath)->getText());
    }

    private function extractDocx(string $filePath): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) throw new RuntimeException('Unable to open DOCX resume.');
        try {
            $parts = [];
            $names = ['word/document.xml'];
            for ($i=0; $i<$zip->numFiles; $i++) {
                $name=$zip->getNameIndex($i);
                if (preg_match('~^word/(?:header|footer)\d+\.xml$~',$name)) $names[]=$name;
            }
            foreach ($names as $name) {
                $xml=$zip->getFromName($name);
                $document=new \DOMDocument();
                if (!$xml || !$document->loadXML($xml, LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) || $document->doctype !== null) {
                    if ($name==='word/document.xml') throw new RuntimeException('Invalid DOCX resume structure.');
                    continue;
                }
                $xpath=new \DOMXPath($document);
                $xpath->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                foreach ($xpath->query('//w:p') as $paragraph) {
                    $line='';
                    foreach ($xpath->query('.//w:t | .//w:tab | .//w:br | .//w:cr',$paragraph) as $node) {
                        // Nested text-box paragraphs are processed separately, not twice.
                        $parent=$node->parentNode;
                        while ($parent && $parent->localName!=='p') $parent=$parent->parentNode;
                        if (!$parent || !$parent->isSameNode($paragraph)) continue;
                        $line .= match ($node->localName) {'t'=>$node->textContent,'tab'=>' ',default=>"\n"};
                    }
                    if (trim($line)!=='') $parts[]=trim($line);
                }
            }
            return $this->cleanText(implode("\n",$parts));
        } finally { $zip->close(); }
    }

    private function extractDoc(string $filePath): string
    {
        $antiwordPath='/home/u390228484/tools/antiword/usr/bin/antiword';
        $antiwordHome='/home/u390228484/tools/antiword/usr/share/antiword';
        if (!is_file($antiwordPath) || !is_executable($antiwordPath)) throw new RuntimeException('DOC resume extraction tool is not available.');
        if (!function_exists('proc_open')) throw new RuntimeException('DOC resume extraction is not supported by the server configuration.');
        $process=new \Symfony\Component\Process\Process([$antiwordPath,'-m','UTF-8.txt','-w','0',$filePath],null,['ANTIWORDHOME'=>$antiwordHome]);
        $process->setTimeout(15);
        try { $process->run(); } catch (\Throwable $exception) { throw new RuntimeException('Unable to process DOC resume.',0,$exception); }
        if (!$process->isSuccessful()) throw new RuntimeException('Unable to extract text from DOC resume. Please upload a valid DOC, DOCX or PDF file.');
        $text=$this->cleanText($process->getOutput());
        if ($text==='') throw new RuntimeException('No readable text was found in the DOC resume.');
        return $text;
    }

    private function cleanText(string $text): string
    {
        $text=str_replace(["\r\n","\r","\f","\v"],["\n","\n","\n\n","\n"],$text);
        $text=str_replace(["\u{00A0}","\u{2007}","\u{202F}","\u{2002}","\u{2003}","\u{2009}"],' ',$text);
        $text=str_replace(["\u{FEFF}","\u{200B}","\u{2060}","\u{00AD}"],'',$text);
        $text=str_replace(["\u{FB00}","\u{FB01}","\u{FB02}","\u{FB03}","\u{FB04}"],['ff','fi','fl','ffi','ffl'],$text);
        $text=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/','',$text)??$text;
        $text=str_replace("\t",' ',$text);
        $text=preg_replace('/[ ]{2,}/',' ',$text)??$text;
        $text=preg_replace('/ *\n */',"\n",$text)??$text;
        $text=preg_replace('/\n{3,}/',"\n\n",$text)??$text;
        return trim($text);
    }
}
