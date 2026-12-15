<?php
/**
 * Pilihan tema warna SIMAD.
 * Dipakai oleh templates/header.php, templates/user_header.php,
 * templates/footer.php, dan templates/user_footer.php.
 */

if (!function_exists('simad_theme_options')) {
    function simad_theme_options(): array
    {
        return [
            ['id' => 'biru',    'label' => 'Biru',    'color' => '#6777ef', 'group' => 'solid'],
            ['id' => 'hijau',   'label' => 'Hijau',   'color' => '#15803d', 'group' => 'solid'],
            ['id' => 'tosca',   'label' => 'Tosca',   'color' => '#0f766e', 'group' => 'solid'],
            ['id' => 'ungu',    'label' => 'Ungu',    'color' => '#7c3aed', 'group' => 'solid'],
            ['id' => 'oranye',  'label' => 'Oranye',  'color' => '#c2410c', 'group' => 'solid'],
            ['id' => 'merah',   'label' => 'Merah',   'color' => '#be123c', 'group' => 'solid'],
            ['id' => 'samudra', 'label' => 'Samudra', 'color' => 'linear-gradient(135deg, #38bdf8 0%, #2563eb 50%, #7c3aed 100%)', 'group' => 'gradient'],
            ['id' => 'senja',   'label' => 'Senja',   'color' => 'linear-gradient(135deg, #fb7185 0%, #db2777 50%, #7c3aed 100%)', 'group' => 'gradient'],
            ['id' => 'aurora',  'label' => 'Aurora',  'color' => 'linear-gradient(135deg, #34d399 0%, #0d9488 50%, #2563eb 100%)', 'group' => 'gradient'],
        ];
    }
}

if (!function_exists('simad_theme_default')) {
    function simad_theme_default(): string
    {
        return 'biru';
    }
}

if (!function_exists('simad_theme_feature_code')) {
    function simad_theme_feature_code(): string
    {
        return 'settings.theme';
    }
}

if (!function_exists('simad_theme_enabled')) {
    /**
     * Fitur tema mengikuti entitlement paket. Di lingkungan lokal selalu aktif.
     * Bila fitur tidak aktif, pemilih tidak dirender dan tema dipaksa default.
     */
    function simad_theme_enabled(): bool
    {
        if (!function_exists('simad_feature_entitled')) {
            return true;
        }
        return simad_feature_entitled(simad_theme_feature_code());
    }
}

if (!function_exists('simad_theme_render_init')) {
    function simad_theme_render_init(): void
    {
        $enabled = simad_theme_enabled();
        $ids = $enabled ? array_column(simad_theme_options(), 'id') : [];
        $default = simad_theme_default();
        ?>
    <script>
    (function () {
        var key = 'simad_theme';
        var enabled = <?php echo $enabled ? 'true' : 'false'; ?>;
        var allowed = <?php echo json_encode($ids, JSON_UNESCAPED_SLASHES); ?>;
        var fallback = <?php echo json_encode($default); ?>;
        var theme = fallback;
        if (enabled) {
            try {
                var saved = window.localStorage ? window.localStorage.getItem(key) : null;
                if (saved && allowed.indexOf(saved) !== -1) theme = saved;
            } catch (e) {}
        }
        window.SIMAD_THEME_ENABLED = enabled;
        document.documentElement.setAttribute('data-simad-theme', theme);
        document.documentElement.setAttribute('data-simad-theme-feature', enabled ? 'on' : 'off');
    })();
    </script>
        <?php
    }
}

if (!function_exists('simad_theme_render_choices')) {
    function simad_theme_render_choices(?string $group = null): void
    {
        if (!simad_theme_enabled()) {
            return;
        }
        foreach (simad_theme_options() as $theme) {
            if ($group !== null && ($theme['group'] ?? 'solid') !== $group) {
                continue;
            }
            ?>
            <button type="button"
                    class="simad-theme-choice"
                    data-simad-theme-choice="<?php echo htmlspecialchars($theme['id'], ENT_QUOTES, 'UTF-8'); ?>"
                    aria-pressed="false"
                    title="Tema <?php echo htmlspecialchars($theme['label'], ENT_QUOTES, 'UTF-8'); ?>">
                <span class="simad-theme-swatch" style="--simad-swatch: <?php echo htmlspecialchars($theme['color'], ENT_QUOTES, 'UTF-8'); ?>;">
                    <i class="fas fa-check simad-theme-check" aria-hidden="true"></i>
                </span>
                <span><?php echo htmlspecialchars($theme['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            </button>
            <?php
        }
    }
}

if (!function_exists('simad_theme_render_reset')) {
    function simad_theme_render_reset(): void
    {
        if (!simad_theme_enabled()) {
            return;
        }
        ?>
        <button type="button" class="simad-theme-reset" data-simad-theme-choice="reset">
            <i class="fas fa-undo-alt" aria-hidden="true"></i>
            <span>Atur Ulang Tema</span>
        </button>
        <?php
    }
}

if (!function_exists('simad_theme_render_menu')) {
    function simad_theme_render_menu(): void
    {
        if (!simad_theme_enabled()) {
            return;
        }
        ?>
                    <li class="dropdown d-none d-lg-block">
                        <a href="#" data-toggle="dropdown" class="nav-link nav-link-lg simad-theme-toggle" title="Pilih Tema Warna" aria-label="Pilih tema warna" aria-haspopup="true" aria-expanded="false">
                            <i class="fas fa-palette"></i>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right simad-theme-menu" role="menu">
                            <div class="simad-theme-menu-head">
                                <strong>Tema Warna</strong>
                                <span>Pilih tampilan</span>
                            </div>
                            <div class="simad-theme-grid">
                                <?php simad_theme_render_choices('solid'); ?>
                            </div>
                            <div class="simad-theme-subhead">Gradasi</div>
                            <div class="simad-theme-grid">
                                <?php simad_theme_render_choices('gradient'); ?>
                            </div>
                            <?php simad_theme_render_reset(); ?>
                        </div>
                    </li>
        <?php
    }
}

if (!function_exists('simad_theme_render_mobile')) {
    function simad_theme_render_mobile(): void
    {
        if (!simad_theme_enabled()) {
            return;
        }
        ?>
        <div class="simad-theme-mobile">
            <div class="simad-theme-mobile-head">
                <i class="fas fa-palette" aria-hidden="true"></i>
                <span>Tema Warna</span>
            </div>
            <div class="simad-theme-grid">
                <?php simad_theme_render_choices('solid'); ?>
            </div>
            <div class="simad-theme-subhead">Gradasi</div>
            <div class="simad-theme-grid">
                <?php simad_theme_render_choices('gradient'); ?>
            </div>
            <?php simad_theme_render_reset(); ?>
        </div>
        <?php
    }
}
