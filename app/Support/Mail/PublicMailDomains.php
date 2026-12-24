<?php

namespace App\Support\Mail;

/**
 * Domains where anyone can get an email address: webmail services and the mail
 * that comes with a home internet connection. An address at one says nothing
 * about whom its owner works for, so it can't stand for an organization.
 */
final class PublicMailDomains
{
    /** Services with an address in most countries (hotmail.fr, yahoo.co.uk, …). */
    private const array ANY_COUNTRY = [
        'aol', 'gmx', 'googlemail', 'hotmail', 'live', 'msn', 'outlook', 'yahoo', 'yandex', 'ymail',
    ];

    /** These and anything under them. */
    private const array DOMAINS = [
        // Webmail
        'gmail.com', 'icloud.com', 'me.com', 'mac.com', 'windowslive.com', 'passport.com', 'rocketmail.com',
        'aim.com', 'proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me', 'mail.com', 'email.com', 'usa.com',
        'consultant.com', 'post.com', 'europe.com', 'mail.ru', 'inbox.ru', 'list.ru', 'bk.ru', 'ya.ru', 'web.de',
        't-online.de', 'freenet.de', 'laposte.net', 'orange.fr', 'wanadoo.fr', 'free.fr', 'sfr.fr', 'libero.it',
        'zohomail.com', 'fastmail.com', 'fastmail.fm', 'hushmail.com', 'hush.com', 'tutanota.com', 'tutanota.de',
        'tutamail.com', 'tuta.com', 'tuta.io', 'keemail.me', 'mailfence.com', 'inbox.com', 'inbox.lv', 'hey.com',
        'duck.com', 'mozmail.com', 'privaterelay.appleid.com', 'simplelogin.com', 'qq.com', 'foxmail.com',
        '163.com', '126.com', 'yeah.net', 'sina.com', 'naver.com', 'daum.net', 'hanmail.net', 'rediffmail.com',
        'bigfoot.com', 'lycos.com', 'juno.com', 'netzero.net', 'excite.com',

        // Throwaway addresses
        'mailinator.com', 'guerrillamail.com', '10minutemail.com', 'temp-mail.org', 'yopmail.com', 'trashmail.com',

        // Canadian internet providers
        'shaw.ca', 'telus.net', 'rogers.com', 'bell.net', 'sympatico.ca', 'videotron.ca', 'videotron.qc.ca',
        'cogeco.ca', 'cogeco.net', 'eastlink.ca', 'sasktel.net', 'mts.net', 'mymts.net', 'bellaliant.net',
        'nbnet.nb.ca', 'aliant.net', 'globetrotter.net', 'teksavvy.com', 'execulink.com',
        'primus.ca', 'xplornet.com', 'xplornet.ca', 'northwestel.net', 'tbaytel.net', 'accesscomm.ca', 'uniserve.com',
        'distributel.net', 'novuscom.net', 'nexicom.net', 'persona.ca', 'canada.com',

        // UK internet providers
        'btinternet.com', 'btopenworld.com', 'talk21.com', 'sky.com', 'talktalk.net', 'virginmedia.com', 'virgin.net',
        'blueyonder.co.uk', 'ntlworld.com', 'tiscali.co.uk', 'plus.net', 'plus.com', 'o2.co.uk', 'orange.net',
        'freeserve.co.uk', 'wanadoo.co.uk', 'zen.co.uk', 'manx.net',

        // US internet providers
        'comcast.net', 'xfinity.com', 'verizon.net', 'att.net', 'sbcglobal.net', 'bellsouth.net', 'pacbell.net',
        'ameritech.net', 'swbell.net', 'cox.net', 'charter.net', 'spectrum.net', 'rr.com', 'roadrunner.com',
        'twc.com', 'optonline.net', 'optimum.net', 'earthlink.net', 'mindspring.com', 'centurylink.net',
        'centurytel.net', 'embarqmail.com', 'q.com', 'qwest.net', 'frontier.com', 'frontiernet.net',
        'windstream.net', 'suddenlink.net', 'mediacombb.net', 'cableone.net', 'wowway.com', 'rcn.com',
        'hughes.net', 'tds.net', 'netscape.net',
    ];

    /**
     * Whether anyone can get an address at this domain, or it is under one
     * where they can.
     */
    public static function includes(string $domain): bool
    {
        $domain = EmailDomain::normalize($domain);

        if ($domain === null) {
            return false;
        }

        if (preg_match('/^(?:'.implode('|', self::ANY_COUNTRY).')\.(?:com|net|[a-z]{2}|com?\.[a-z]{2})$/', $domain) === 1) {
            return true;
        }

        $labels = explode('.', $domain);

        while (count($labels) > 1) {
            if (in_array(implode('.', $labels), self::DOMAINS, true)) {
                return true;
            }

            array_shift($labels);
        }

        return false;
    }

    /**
     * Why people at such a domain can't ask to join an organization.
     */
    public static function refusal(string $domain): string
    {
        return __('Anyone can get an email address at :domain, so people there can’t ask to join. Invite them instead.', ['domain' => $domain]);
    }
}
