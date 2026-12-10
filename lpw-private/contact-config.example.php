<?php
// Copy to contact-config.php, fill in, and upload to the host at:
//   /home/users/web/b2558/nf.loewenpropertyworksc/lpw-private/contact-config.php
// i.e. a NEW folder NEXT TO public_html_static (not inside it), so it can never be served.
// The filled-in contact-config.php is gitignored. Never commit it.
return [
    // Cloudflare dashboard > Turnstile > (widget) > Secret Key
    'turnstile_secret' => 'PASTE_TURNSTILE_SECRET_KEY_HERE',

    // NEW Formspree form (Formspree > Loewen Property Works > + New form).
    // Not the old mojdqyvy one: bots have that address saved forever.
    'formspree_url'    => 'https://formspree.io/f/PASTE_NEW_HASHID',
];
