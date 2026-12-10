<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property list<string> $to
 * @property list<string> $cc
 * @property list<string>|null $reply_to
 * @property list<string>|null $labels
 */
class Message extends Model
{
    protected $guarded = [];

    protected $hidden = ['raw_mime', 'body_html', 'reply_to'];

    /** HTML-only mail imported before HtmlText kept raw entities in its stored text. */
    public function plainText(): string
    {
        $text = (string) $this->body_text;

        return $this->body_html && preg_match('/&(#\d+|#x[0-9a-f]+|[a-z]+);/i', $text)
            ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text;
    }

    protected function casts(): array
    {
        return ['to' => 'array', 'cc' => 'array', 'reply_to' => 'array', 'labels' => 'array', 'is_read' => 'boolean', 'starred' => 'boolean',
            'important' => 'boolean', 'snoozed_until' => 'datetime',
            'has_attachments' => 'boolean', 'body_text' => 'encrypted', 'body_html' => 'encrypted', 'raw_mime' => 'encrypted'];
    }
}
