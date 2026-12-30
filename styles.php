<?php
/**
 * RARL — the page styles (Tailwind).
 *
 * Deploys build assets/css/site.css and admin.css once (tools/build-css.sh), so
 * visitors download a small finished file. Where those files don't exist, such as a
 * development copy, pages fall back to Tailwind's in-browser build with the same settings.
 * Class names must be written out in full somewhere in the code to be included;
 * ones put together from pieces go in 'safelist'.
 */
function tailwindConfig(bool $admin = false): array {
    if ($admin) return [
        'darkMode' => 'class',
        'safelist' => [['pattern' => '^(bg|text)-(green|red|amber|yellow|orange|blue|gray)-(100|700)$']],   // admin/checkin.php
        'theme' => ['extend' => [
            'colors' => brandTailwindColors(),
            'fontFamily' => ['heading' => [BRAND_FONT_HEADING, BRAND_FONT_SANS, 'system-ui', 'sans-serif']],
            'boxShadow' => ['card' => '0 1px 2px rgba(16,16,16,.04), 0 1px 12px rgba(16,16,16,.05)'],
        ]],
    ];
    return [
        'darkMode' => 'class',
        'theme' => ['extend' => [
            // Warm neutrals: softer than blue-grey on white, and one family for the whole site.
            'colors' => brandTailwindColors() + ['gray' => ['50' => '#faf9f7', '100' => '#f3f1ed', '200' => '#e8e5df', '300' => '#d4d0c8', '400' => '#a19c93', '500' => '#6b665e', '600' => '#544f48', '700' => '#3e3a35', '800' => '#2e2b28', '900' => '#211f1d', '950' => '#191716']],
            'fontWeight' => ['bold' => '600', 'extrabold' => '600', 'black' => '600'],
            'fontFamily' => ['sans' => ['Inter', 'system-ui', 'sans-serif'], 'heading' => ['Sora', 'Inter', 'system-ui', 'sans-serif']],
            'boxShadow' => ['card' => 'none', 'card-hover' => '0 6px 20px -8px rgba(40,30,20,.14)', 'sm' => 'none', 'md' => '0 4px 16px -8px rgba(40,30,20,.14)', 'lg' => '0 8px 24px -12px rgba(40,30,20,.16)', 'xl' => '0 12px 32px -14px rgba(40,30,20,.2)'],
        ]],
    ];
}

/** Goes last in <head>, so utility classes win over the page's own base styles. */
function stylesHeadHtml(bool $admin = false, string $base = ''): string {
    $file = 'assets/css/' . ($admin ? 'admin' : 'site') . '.css';
    if ($v = @filemtime(__DIR__ . '/' . $file)) return '<link rel="stylesheet" href="' . $base . $file . '?v=' . $v . '"/>';
    $c = tailwindConfig($admin); unset($c['safelist']);
    return '<script src="https://cdn.tailwindcss.com"></script><script>tailwind.config=' . json_encode($c, JSON_UNESCAPED_SLASHES) . ';</script>';
}
