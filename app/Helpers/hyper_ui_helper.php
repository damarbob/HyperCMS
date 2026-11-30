<?php
// hyper_ui_helper.php
// What the pages of the new admin use to draw icons and the parts of the design system.

if (! function_exists('icon')) {
    /**
     * An inline icon from the sprite in `public/assets/ui/icons.svg`.
     *
     * @param string $name  The icon, for example `plus`. An unknown or odd name draws the `doc` icon.
     * @param string $class Extra classes, for example `sm`.
     */
    function icon(string $name, string $class = ''): string
    {
        $name  = preg_match('/^[a-z0-9-]+$/', $name) === 1 ? $name : 'doc';
        $class = trim('icon ' . $class);

        return '<svg class="' . attr($class) . '" aria-hidden="true" focusable="false"><use href="' . attr((string) parse_url(base_url('assets/ui/icons.svg'), PHP_URL_PATH)) . '#' . $name . '"/></svg>';
    }
}

if (! function_exists('logo_mark')) {
    /**
     * The Hyper mark, an H drawn as a constellation, for the rail and the sign-in card.
     * It paints in `currentColor`, so the tile around it sets the colours in both themes.
     */
    function logo_mark(): string
    {
        return '<svg viewBox="29.5 28.5 76 76" aria-hidden="true" focusable="false">'
            . '<defs><linearGradient id="hm-bar" gradientUnits="userSpaceOnUse" x1="48" y1="67" x2="87" y2="68"><stop offset="0" stop-color="currentColor" stop-opacity="0"/><stop offset="1" stop-color="currentColor"/></linearGradient></defs>'
            . '<path d="M48 67 L84 62 L84 74 Z" fill="url(#hm-bar)"/>'
            . '<g fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><path d="M45 38 L48 67 L45 96"/><path d="M90 40 L87 68 L90 95"/></g>'
            . '<circle cx="87" cy="68" r="13" fill="currentColor" fill-opacity=".25"/><circle cx="87" cy="68" r="7"/>'
            . '<path d="M45 29 L46.8 36.2 L54 38 L46.8 39.8 L45 47 L43.2 39.8 L36 38 L43.2 36.2 Z M48 56 L50.2 64.8 L59 67 L50.2 69.2 L48 78 L45.8 69.2 L37 67 L45.8 64.8 Z M45 88 L46.6 94.4 L53 96 L46.6 97.6 L45 104 L43.4 97.6 L37 96 L43.4 94.4 Z M90 32 L91.6 38.4 L98 40 L91.6 41.6 L90 48 L88.4 41.6 L82 40 L88.4 38.4 Z M90 86 L91.8 93.2 L99 95 L91.8 96.8 L90 104 L88.2 96.8 L81 95 L88.2 93.2 Z"/>'
            . '</svg>';
    }
}

if (! function_exists('attr')) {
    /**
     * Escape a value for an attribute written between double quotes.
     */
    function attr(?string $value): string
    {
        return App\Cells\Html::attr((string) $value);
    }
}

if (! function_exists('attrs')) {
    /**
     * Write an array as attributes with escaped values. See `App\Cells\Html::attrs()`.
     *
     * @param array<string, mixed> $attributes
     */
    function attrs(array $attributes): string
    {
        return App\Cells\Html::attrs($attributes);
    }
}

if (! function_exists('admin_theme')) {
    /**
     * The colour scheme to draw the page in, `light`, `dark` or `system`. The signed-in user's own choice comes first,
     * then the cookie the sign in page uses, and without either the page follows the system.
     */
    function admin_theme(): string
    {
        $choice = null;

        // While the site is being installed there is no database, so nobody is signed in and nothing may ask for one.
        $user = \App\Libraries\Install\InstallState::current()->open() ? null : auth()->user();
        if ($user !== null) {
            $choice = setting()->get('Hyper.theme', 'user:' . $user->id);
        }
        $choice ??= service('request')->getCookie('hyper_theme');

        return in_array($choice, ['light', 'dark'], true) ? $choice : 'system';
    }
}

if (! function_exists('site_name')) {
    /**
     * The name of the site, as saved on the settings page, or the one the configuration gives when none is saved. A page
     * that is drawn before there is a database, or while it cannot be read, gets the configured one.
     */
    function site_name(): string
    {
        $configured = (string) config(\Config\Hyper::class)->appName;
        if (\App\Libraries\Install\InstallState::current()->open()) {
            return $configured;
        }

        try {
            $name = setting('Hyper.appName');
        } catch (\Throwable) {
            return $configured;
        }

        return is_string($name) && trim($name) !== '' ? $name : $configured;
    }
}

if (! function_exists('ui')) {
    /**
     * Draw one part of the design system, for example `ui('button', ['label' => 'Save', 'variant' => 'primary'])`.
     *
     * The parts are the view cells in `app/Cells`, named by the class without `Cell`, in camel case.
     *
     * @param array<string, mixed> $params The public properties of the cell.
     */
    function ui(string $name, array $params = []): string
    {
        return view_cell('App\\Cells\\' . ucfirst($name) . 'Cell', $params);
    }
}
