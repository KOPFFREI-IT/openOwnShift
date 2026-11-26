<?php
/**
 * Ein hochgeladenes SVG-Logo darf keinen ausführbaren Inhalt enthalten, auch
 * nicht in Schreibweisen, die eine einfache Suche nach "<script" übersieht.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class LogoSvgTest extends TestCase
{
    private function unbedenklich(string $svg): bool
    {
        return (new ReflectionMethod(\SettingsController::class, 'isSafeSvg'))->invoke(null, $svg);
    }

    public static function gefaehrlich(): array
    {
        $svg = fn(string $inhalt) => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:s="http://www.w3.org/2000/svg">' . $inhalt . '</svg>';
        return [
            'script' => [$svg('<script>alert(1)</script>')],
            'script mit Präfix' => [$svg('<s:script>alert(1)</s:script>')],
            'Event-Handler' => [$svg('<rect onload="alert(1)"/>')],
            'Event-Handler mit Zeilenumbruch' => [$svg("<rect\nonclick =\"alert(1)\"/>")],
            'javascript: in xlink:href' => [$svg('<a xlink:href="javascript:alert(1)"><rect/></a>')],
            'javascript: als Zeichenreferenz' => [$svg('<a href="&#106;avascript:alert(1)"><rect/></a>')],
            'javascript: mit Tabulator' => [$svg("<a href=\"java\tscript:alert(1)\"><rect/></a>")],
            'foreignObject' => [$svg('<foreignObject><body xmlns="http://www.w3.org/1999/xhtml">x</body></foreignObject>')],
            'iframe' => [$svg('<iframe src="https://example.test"/>')],
            'embed' => [$svg('<embed src="x.swf"/>')],
            'object' => [$svg('<object data="x.html"/>')],
            'Entität' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "y">]>' . $svg('&x;')],
            'PHP' => [$svg('<?php echo 1; ?>')],
            'eingebettetes XSLT' => ['<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="#s"?>' . $svg('<rect/>')],
            'XSLT-Element' => [$svg('<xsl:stylesheet xmlns:xsl="http://www.w3.org/1999/XSL/Transform" id="s"/>')],
        ];
    }

    #[DataProvider('gefaehrlich')]
    public function testGefaehrlichesSvgWirdAbgelehnt(string $svg): void
    {
        $this->assertFalse($this->unbedenklich($svg));
    }

    public function testNormalesLogoIstErlaubt(): void
    {
        $svg = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" font-family="Arial">'
            . '<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs>'
            . '<rect width="10" height="10" fill="url(#g)" style="position: absolute"/><text>Logo on top</text></svg>';

        $this->assertTrue($this->unbedenklich($svg));
    }
}
