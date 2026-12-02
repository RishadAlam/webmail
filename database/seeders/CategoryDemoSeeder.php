<?php

namespace Database\Seeders;

use App\Models\Mailbox;
use App\Models\Message;
use Illuminate\Database\Seeder;

/** Fictional Promotions, Social, Updates and Forums mail for reviewing the inbox tabs locally. */
class CategoryDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing') || config('webmail.provider') !== 'mock') {
            throw new \RuntimeException('Fictional seed is local/mock only.');
        }
        $box = Mailbox::where('email', 'mira@webmail.test')->first();
        if (! $box) {
            throw new \RuntimeException('Run DemoSeeder first.');
        }
        $fixtures = [
            ['promotions', 'Paper & Ink Supply', 'news@paperink.example', 'Winter paper sale: 20% off sketchbooks', 'Our winter range of sketchbooks and fine papers is now 20% off for a short while.', true],
            ['promotions', 'Studio Lighting Co.', 'hello@studiolight.example', 'New desk lamps have arrived', 'Three new warm-light desk lamps for long drawing sessions.', true],
            ['promotions', 'Framers Guild', 'offers@framers.example', 'Free shipping on frames this week', 'Order any two frames and shipping is on us.', false],
            ['social', 'Sketch Circle', 'notifications@sketchcircle.example', 'Leah Brooks commented on your sketch', 'Lovely line work on the new collection study.', true],
            ['social', 'Makers Network', 'members@makers.example', 'You have 2 new connection requests', 'Two makers near you would like to connect.', false],
            ['updates', 'Parcel Post', 'no-reply@parcelpost.example', 'Your order has shipped', 'Your sample pack is on its way and should arrive on Friday.', true],
            ['updates', 'Cloud Calendar', 'calendar@cloudcal.example', 'Reminder: Studio review on Tuesday at 10', 'This is a reminder for the studio review on Tuesday at 10.', false],
            ['forums', 'Type Lovers List', 'list@typelovers.example', '[type] Favourite serif for long reading?', 'A new thread is asking about serif faces for long reading.', true],
        ];
        foreach ($fixtures as $i => [$category, $name, $email, $subject, $body, $unread]) {
            $messageId = '<category-fixture-'.($i + 1).'@example.net>';
            if (Message::where('mailbox_id', $box->id)->where('message_id', $messageId)->exists()) {
                continue;
            }
            $raw = "From: $name <$email>\r\nTo: {$box->email}\r\nSubject: $subject\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$body";
            Message::create(['mailbox_id' => $box->id, 'thread_id' => 'category-fixture-'.($i + 1), 'message_id' => $messageId,
                'from_name' => $name, 'from_email' => $email, 'to' => [$box->email], 'cc' => [], 'subject' => $subject,
                'body_text' => $body, 'raw_mime' => $raw, 'is_read' => ! $unread, 'labels' => [], 'category' => $category,
                'logical_bytes' => strlen($raw) + strlen($body), 'created_at' => now()->subMinutes(40 + $i * 70)]);
        }
    }
}
