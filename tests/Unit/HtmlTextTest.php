<?php

namespace Tests\Unit;

use App\Services\HtmlText;
use PHPUnit\Framework\TestCase;

class HtmlTextTest extends TestCase
{
    public function test_html_only_mail_becomes_readable_text(): void
    {
        $html = '<style>p{color:red}</style><div>Yes, I&nbsp;received it.</div><br>'
            .'<div>On Sat &lt;studio@example.test&gt; wrote:</div><blockquote><p>Tea&amp;cake</p></blockquote>';

        $this->assertSame("Yes, I received it.\n\nOn Sat <studio@example.test> wrote:\n\nTea&cake", HtmlText::from($html));
    }
}
