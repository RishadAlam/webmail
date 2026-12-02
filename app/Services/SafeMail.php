<?php

namespace App\Services;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class SafeMail
{
    public function html(string $html): string
    {
        $config = (new HtmlSanitizerConfig)->allowSafeElements()->dropElement('img')->dropElement('style')
            ->dropElement('svg')->dropElement('form')->dropElement('iframe')->allowLinkSchemes(['https', 'http', 'mailto'])
            ->forceAttribute('a', 'rel', 'noreferrer noopener')->forceAttribute('a', 'target', '_blank')->withMaxInputLength(262144);

        return (new HtmlSanitizer($config))->sanitize($html);
    }

    /**
     * Sanitized HTML for the sandboxed reading frame. Inline styles and presentational
     * attributes stay so mail keeps its layout; the frame's CSP blocks every network load,
     * so CSS url() values and remote images cannot fetch anything.
     */
    public function display(string $html): string
    {
        $config = (new HtmlSanitizerConfig)->allowSafeElements()->allowElement('center')->allowElement('font', ['color', 'face', 'size'])
            ->allowAttribute('style', '*')->allowAttribute('bgcolor', '*')->allowAttribute('valign', '*')->allowAttribute('cellpadding', '*')
            ->allowAttribute('cellspacing', '*')->allowAttribute('border', '*')
            ->dropElement('img')->dropElement('style')->dropElement('svg')->dropElement('form')->dropElement('iframe')
            ->allowLinkSchemes(['https', 'http', 'mailto'])->forceAttribute('a', 'rel', 'noreferrer noopener')->forceAttribute('a', 'target', '_blank')
            ->withMaxInputLength(1048576);

        return (new HtmlSanitizer($config))->sanitize($html);
    }
}
