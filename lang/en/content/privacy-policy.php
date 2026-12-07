<?php
declare(strict_types=1);

defined('KALYX_ENTRY') || exit;

// Standard privacy and cookie policy in English (ADR-0042). General GDPR template: the
// bracketed data must be completed and the text reviewed by a professional for each case.
// Placeholders: {site} (site name, already escaped) and {preferences} (privacy preferences link).
return [
    'title' => 'Privacy and cookie policy',
    'slug' => 'privacy-policy',
    'intro' => '<p><em>Complete the details in brackets and review the text before publishing this page.</em> This text is a general template and does not replace legal advice.</p>',
    'sections' => [
        ['Who is the data controller', '<p>The controller of the personal data collected on <strong>{site}</strong> is:</p>'
            . '<ul><li><strong>Owner:</strong> [Name or company name]</li><li><strong>Tax ID:</strong> [Tax ID]</li>'
            . '<li><strong>Address:</strong> [Postal address]</li><li><strong>Contact email:</strong> [email@example.com]</li></ul>'
            . '<p>You can write to that address about any matter concerning your data.</p>'],
        ['What data we collect and why', '<p>We only process the data you provide voluntarily through the forms on this site (for example, contact, surveys, suggestions or registrations). Each form shows which data are required. We use them to:</p>'
            . '<ul><li><strong>Answer your enquiries</strong> and handle your requests.</li><li><strong>Learn your opinion</strong> through surveys, to improve our services.</li>'
            . '<li><strong>Manage registrations</strong> or bookings, when there are any.</li></ul>'
            . '<p>We do not make automated decisions or build profiles with your data.</p>'],
        ['Legal basis', '<p>We process your data with your <strong>consent</strong>, which you give by ticking the acceptance box before sending a form (Art. 6(1)(a) GDPR) and, where applicable, to handle a relationship you have requested (Art. 6(1)(b) GDPR). You can withdraw your consent at any time, without affecting the processing carried out before.</p>'],
        ['How long we keep them', '<p>We keep the data for as long as needed for the purpose for which they were collected and, afterwards, for the applicable legal periods. Some forms have an automatic deletion period: once it has passed, the responses are deleted.</p>'],
        ['Who we share them with', '<p>We do not share your data with third parties, except where required by law. Our web hosting and email providers ([names of the providers]) may access them, only to provide their services to us and with the safeguards of the GDPR.</p>'],
        ['Your rights', '<p>You can exercise at any time your rights of <strong>access, rectification, erasure, objection, restriction of processing and portability</strong> by writing to [email@example.com] and stating which right you wish to exercise.</p>'
            . '<p>If you consider that we have not handled your request properly, you can lodge a complaint with the competent data protection supervisory authority.</p>'],
        ['Security', '<p>We apply technical and organisational measures to protect your data: encrypted communications, restricted access to the administration panel, hashed passwords and a log of the actions taken on the data. We do not store your IP address with form responses.</p>'],
        ['Cookies and storage in your browser', '<p>This site <strong>does not use analytics or advertising cookies</strong>.</p>'
            . '<ul><li><strong>Technical:</strong> only the administration panel uses a session cookie, which is essential to sign in. Visitors do not receive any cookie from this site.</li>'
            . '<li><strong>Your privacy choice:</strong> if you accept or reject the privacy notice, we store that choice in your browser\'s local storage (it is not a cookie and it does not leave your device) so we do not ask again.</li>'
            . '<li><strong>Third-party content:</strong> some pages include videos or maps from other services (YouTube, Vimeo, Google Maps or OpenStreetMap). Those services may set their own cookies, so they are only loaded if you accept them in the privacy notice or if you press «Load» on each item. You can check their policies on their websites.</li></ul>'
            . '<p>You can change your choice at any time: <a href="{preferences}">privacy preferences</a>. You can also delete this site\'s data from your browser settings.</p>'],
        ['Changes to this policy', '<p>We may update this policy to adapt it to legal or site changes. The version in force is always the one published on this page.</p><p><em>Last updated: [date]</em></p>'],
    ],
];
