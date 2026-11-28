<?php

/*
 * Webmail hosts. A visit from one is a referral: medium `referral`, channel
 * Referral. Email is a channel only when the link was tagged as email
 * (conf/channels.php), so these hosts are here to keep them off the search
 * list, whose `google`, `yahoo`, `live` and `aol` would otherwise read them as
 * organic.
 *
 * Each `domain` is matched as whole labels of the referring host or tagged
 * source (Classes\Cube\SiteLists), so a subdomain matches and a longer name
 * does not. A host on two lists goes to the list of its longest matching
 * entry: mail.google.com is here and not search. Extend it with a file of the
 * same name in the data directory.
 */
return [
    ['domain' => 'mail.google.com'],
    ['domain' => 'inbox.google.com'],
    ['domain' => 'outlook.live.com'],
    ['domain' => 'mail.live.com'],
    ['domain' => 'outlook.office.com'],
    ['domain' => 'outlook.office365.com'],
    ['domain' => 'mail.yahoo.com'],
    ['domain' => 'mail.yahoo.co.jp'],
    ['domain' => 'mail.aol.com'],
    ['domain' => 'mail.yandex.ru'],
    ['domain' => 'mail.yandex.com'],
    ['domain' => 'mail.naver.com'],
    ['domain' => 'mail.daum.net'],
    ['domain' => 'email.seznam.cz'],
    ['domain' => 'poczta.onet.pl'],
    ['domain' => 'poczta.wp.pl'],
    ['domain' => 'mail.rambler.ru'],
];
