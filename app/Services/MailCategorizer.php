<?php

namespace App\Services;

use ZBateson\MailMimeParser\IMessage;

/** Sorts incoming mail into Gmail-style inbox categories from its headers. Mailbox filters still override it. */
class MailCategorizer
{
    private const SOCIAL_DOMAINS = [
        'facebook.com', 'facebookmail.com', 'instagram.com', 'linkedin.com', 'twitter.com', 'x.com',
        'pinterest.com', 'tiktok.com', 'redditmail.com', 'reddit.com', 'youtube.com', 'discord.com',
        'quora.com', 'snapchat.com', 'threads.net', 'tumblr.com', 'medium.com', 'nextdoor.com', 'meetup.com',
    ];

    private const FORUM_DOMAINS = ['googlegroups.com', 'groups.io', 'discoursemail.com'];

    private const UPDATE_SENDERS = '/^(no-?reply|do-?not-?reply|notifications?|alerts?|receipts?|billing|orders?|invoices?|security|updates?|mailer-daemon|calendar)([._+-]|$)/';

    private const UPDATE_SUBJECTS = '/\b(receipt|invoice|order|shipped|shipping|delivery|delivered|payment|statement|verify|verification|confirm|password|security alert|sign-?in|login|appointment|reservation|booking|ticket|reminder|subscription renew)/i';

    private const PROMOTION_HEADERS = ['X-Mailchimp-Campaign', 'X-Campaign', 'X-Campaign-Id', 'X-MC-User', 'X-Mailgun-Tag', 'X-SG-EID', 'X-Marketo-Id', 'X-HubSpot-Id', 'X-Klaviyo-Campaign'];

    private const PROMOTION_SUBJECTS = '/(\d+\s?% off|\bsale\b|\bdeal|\boffer\b|\bdiscount|\bcoupon|\bfree shipping|\bnewsletter|\blimited time|\bshop now|\bnew arrivals)/i';

    public function classify(IMessage $mime): string
    {
        $from = strtolower((string) $mime->getHeaderValue('From'));
        $at = strrpos($from, '@');
        $domain = $at === false ? '' : substr($from, $at + 1);
        $local = $at === false ? $from : substr($from, 0, $at);
        $subject = (string) $mime->getHeaderValue('Subject');
        $bulk = $mime->getHeader('List-Unsubscribe') !== null
            || in_array(strtolower((string) $mime->getHeaderValue('Precedence')), ['bulk', 'list'], true);

        if ($this->matchesDomain($domain, self::SOCIAL_DOMAINS)) {
            return 'social';
        }
        if ($mime->getHeader('List-Post') !== null || $this->matchesDomain($domain, self::FORUM_DOMAINS)) {
            return 'forums';
        }
        $automated = preg_match(self::UPDATE_SENDERS, $local) === 1
            || ! in_array(strtolower((string) $mime->getHeaderValue('Auto-Submitted')), ['', 'no'], true);
        if ($automated && preg_match(self::UPDATE_SUBJECTS, $subject) === 1) {
            return 'updates';
        }
        foreach (self::PROMOTION_HEADERS as $header) {
            if ($mime->getHeader($header) !== null) {
                return 'promotions';
            }
        }
        if ($bulk) {
            return preg_match(self::PROMOTION_SUBJECTS, $subject) === 1 || ! $automated ? 'promotions' : 'updates';
        }

        return $automated ? 'updates' : 'primary';
    }

    /** @param list<string> $domains */
    private function matchesDomain(string $domain, array $domains): bool
    {
        foreach ($domains as $candidate) {
            if ($domain === $candidate || str_ends_with($domain, '.'.$candidate)) {
                return true;
            }
        }

        return false;
    }
}
