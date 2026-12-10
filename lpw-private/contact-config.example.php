<?php
// Copy to contact-config.php, fill in, and upload it to a NEW folder called
// lpw-private that sits NEXT TO public_html_static (not inside it), so it can
// never be served:
//   <hosting home>/lpw-private/contact-config.php
//   <hosting home>/public_html_static/lpw-contact.php
// The filled-in contact-config.php is gitignored. Never commit it.
return [
    // Cloudflare dashboard > Turnstile > (widget) > Secret Key
    'turnstile_secret' => 'PASTE_TURNSTILE_SECRET_KEY_HERE',

    // NEW Formspree form (Formspree > Loewen Property Works > + New form).
    // Not the old mojdqyvy one: bots have that address saved forever.
    'formspree_url'    => 'https://formspree.io/f/PASTE_NEW_HASHID',
];
