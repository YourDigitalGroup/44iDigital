<?php
// Repairs to the /blog listing page's own chrome (blog.html lives only on the
// server, so the repo-wide passes never reached it). Called on every card
// regen (cmsBlogRegenListing in api.php, run by blog_reindex) and idempotent:
// a page that is already right comes back byte-identical.
//
//  1. Nav/footer links: the template carried "#" placeholders and old relative
//     slugs (agencies, tv-radio, services#tier-1 …) that 301 or point at
//     anchors that don't exist. They now match every other page's nav. The
//     dead "Partner Login" placeholder (no other page has it) is dropped.
//  2. Google Tag Manager: the custom-head copy duplicated the foundry-analytics
//     loader (same container) and double-counted page views. One copy stays.
//  3. Shared assets use the same cache-busted versions as the main pages.
//  4. Social image tags point at the canonical www host (apex 301s).
//  5. The CMS SEO block's business node becomes the site's #organization (no
//     blank street/ZIP) and its page node gets the /blog#webpage @id — the same
//     output the fixed seoBuildSchema() in admin/index.html produces.
//  6. The full Organization node (Sioux Falls headquarters) the page refers to
//     is copied in from the homepage when the page has none.

function cmsBlogChromeLinks($src) {
    $src = str_replace(
        ['<a href="#">Who We Serve</a>', '<a href="#">Privacy Policy</a>', '<a href="#">Terms of Service</a>', '<a href="#">Accessibility Statement</a>'],
        ['<a href="/who-we-serve/">Who We Serve</a>', '<a href="/privacy">Privacy Policy</a>', '<a href="/terms">Terms of Service</a>', '<a href="/accessibility">Accessibility Statement</a>'],
        $src);
    $src = preg_replace('~\n[ \t]*<a href="#">Partner Login</a>~', '', $src);
    $map = ['tv-radio' => '/who-we-serve/tv-radio/', 'agencies' => '/who-we-serve/agencies/', 'publishers' => '/who-we-serve/publishers/',
            'ooh' => '/who-we-serve/ooh/', 'services' => '/services/', 'services#tier-1' => '/services/online-visibility/',
            'services#tier-2' => '/services/content-marketing/', 'services#tier-3' => '/services/targeted-digital/',
            'why-44i' => '/why-44i', 'success-stories' => '/stories/', 'blog' => '/blog', 'book-a-demo' => '/book-a-demo'];
    return preg_replace_callback('~href="(tv-radio|agencies|publishers|ooh|services(?:#tier-[123])?|why-44i|success-stories|blog|book-a-demo)"~',
        fn($m) => 'href="' . $map[$m[1]] . '"', $src);
}

function cmsBlogChromeGtm($src) {
    // Only when the foundry-analytics block really loads GTM, so the page never ends up with none.
    if (preg_match('~<!-- foundry-analytics:start -->[\s\S]*?googletagmanager\.com/gtm\.js[\s\S]*?<!-- foundry-analytics:end -->~', $src)) {
        $src = preg_replace('~<!-- Google Tag Manager -->[\s\S]*?<!-- End Google Tag Manager -->\n?~', '', $src);
    }
    if (preg_match('~<!-- foundry-analytics-body:start -->[\s\S]*?googletagmanager\.com/ns\.html~', $src)) {
        $src = preg_replace('~<!-- Google Tag Manager \(noscript\) -->[\s\S]*?<!-- End Google Tag Manager \(noscript\) -->\n?~', '', $src);
    }
    return $src;
}

function cmsBlogChromeAssets($src, $root) {
    // Repo-managed pages that link all four (the homepage inlines its CSS).
    $home = '';
    foreach (['index.html', 'why-44i.html'] as $p) if (is_file($root . '/' . $p)) $home .= (string)file_get_contents($root . '/' . $p);
    preg_match_all('~(shared\.css|nav\.js|adaptify\.js|willow\.js)\?v=([A-Za-z0-9._-]+)~', $home, $mm, PREG_SET_ORDER);
    $ver = []; foreach ($mm as $m) $ver[$m[1]] = $m[2];
    if (!$ver) return $src;
    return preg_replace_callback('~((?:src|href)="/?)(shared\.css|nav\.js|adaptify\.js|willow\.js)(\?v=[^"]*)?"~',
        fn($m) => isset($ver[$m[2]]) ? $m[1] . $m[2] . '?v=' . $ver[$m[2]] . '"' : $m[0], $src);
}

function cmsBlogChromeSchema($src, $root) {
    $src = preg_replace('~(<meta (?:property|name)="(?:og|twitter):image" content=")https://44idigital\.com/~', '$1https://www.44idigital.com/', $src);
    $src = preg_replace_callback('~(<script type="application/ld\+json" data-fourge-seo="">)(.*?)(</script>)~s', function ($m) {
        $d = json_decode($m[2], true);
        if (!is_array($d) || !isset($d['@graph']) || !is_array($d['@graph'])) return $m[0];
        $orgTypes = ['LocalBusiness', 'Organization', 'ProfessionalService', 'HomeAndConstructionBusiness', 'GeneralContractor', 'Store', 'Restaurant'];
        foreach ($d['@graph'] as $i => $n) {
            if (!is_array($n) || isset($n['@id'])) continue;
            $t = $n['@type'] ?? '';
            if (in_array($t, $orgTypes, true) && ($n['name'] ?? '') === '44i Digital') {
                $o = ['@type' => $t, '@id' => rtrim((string)($n['url'] ?? 'https://www.44idigital.com'), '/') . '/#organization', 'name' => $n['name']];
                foreach (['url', 'logo', 'telephone', 'email'] as $k) if (isset($n[$k])) $o[$k] = $n[$k];
                $a = is_array($n['address'] ?? null) ? $n['address'] : [];
                if (!empty($a['streetAddress']) && !empty($a['addressLocality'])) {
                    $ad = ['@type' => 'PostalAddress', 'streetAddress' => $a['streetAddress'], 'addressLocality' => $a['addressLocality']];
                    if (!empty($a['addressRegion'])) $ad['addressRegion'] = $a['addressRegion'];
                    if (!empty($a['postalCode'])) $ad['postalCode'] = $a['postalCode'];
                    $ad['addressCountry'] = $a['addressCountry'] ?: 'US';
                    $o['address'] = $ad;
                }
                if (isset($n['sameAs'])) $o['sameAs'] = $n['sameAs'];
                $d['@graph'][$i] = $o;
            } elseif (!empty($n['url'])) {
                $url = str_replace('https://44idigital.com', 'https://www.44idigital.com', (string)$n['url']);
                $p = ['@type' => $t, '@id' => $url . '#webpage', 'name' => $n['name'] ?? '', 'url' => $url];
                if (isset($n['description'])) $p['description'] = $n['description'];
                $d['@graph'][$i] = $p;
            }
        }
        return $m[1] . str_replace('</', '<\/', json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . $m[3];
    }, $src);
    if (!preg_match('~"@type":\s*"Organization"~', $src)) {
        $home = is_file($root . '/index.html') ? (string)file_get_contents($root . '/index.html') : '';
        if (preg_match('~<script type="application/ld\+json">\{"@context": "https://schema\.org","@type": "Organization",[\s\S]*?</script>~', $home, $om)) {
            $src = preg_replace('~</head>~i', $om[0] . "\n</head>", $src, 1);
        }
    }
    return $src;
}

function cmsBlogListingChrome($src, $root) {
    return cmsBlogChromeSchema(cmsBlogChromeAssets(cmsBlogChromeGtm(cmsBlogChromeLinks($src)), $root), $root);
}
