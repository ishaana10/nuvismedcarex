<?php
/**
 * Single source of truth for app navigation.
 * Used by the sidebar (desktop rail + mobile drawer) and the command palette.
 *
 * Each item: id (matches $activePage), label, icon, url, group,
 * optional 'roles' (only shown to those roles) and 'keywords' for search.
 */
if (!function_exists('nxNavItems')) {
    function nxNavItems(string $role): array {
        $items = [
            ['id' => 'dashboard',      'label' => 'Dashboard',          'icon' => 'space_dashboard',       'url' => 'index.php',          'group' => 'Clinic',     'keywords' => 'home overview today queue'],
            ['id' => 'patients',       'label' => 'Patients',           'icon' => 'groups',                'url' => 'patients.php',       'group' => 'Clinic',     'keywords' => 'records charts directory'],
            ['id' => 'calendar',       'label' => 'Appointments',       'icon' => 'calendar_month',        'url' => 'appointment.php',    'group' => 'Clinic',     'keywords' => 'schedule booking calendar'],
            ['id' => 'clinical-visit', 'label' => 'Clinical encounter', 'icon' => 'stethoscope',           'url' => 'clinical_visit.php', 'group' => 'Clinic',     'keywords' => 'visit soap vitals prescription notes'],
            ['id' => 'contacts',       'label' => 'Contacts',           'icon' => 'contacts',              'url' => 'contacts.php',       'group' => 'Clinic',     'keywords' => 'referrers specialists hospitals labs employers directory address book'],
            ['id' => 'referral-sources', 'label' => 'Referral sources', 'icon' => 'campaign',              'url' => 'referral_sources.php', 'group' => 'Operations', 'keywords' => 'referred by walk-in radio facebook marketing where patients come from report'],
            ['id' => 'billing',        'label' => 'Billing',            'icon' => 'receipt_long',          'url' => 'billing.php',        'group' => 'Operations', 'keywords' => 'invoices payments  financials'],
            ['id' => 'reports',        'label' => 'Reports',            'icon' => 'bar_chart',             'url' => 'reports.php',        'group' => 'Operations', 'keywords' => 'revenue debtors aging missed appointments payments new patients performance'],
            ['id' => 'inventory',      'label' => 'Inventory',          'icon' => 'inventory_2',           'url' => 'inventory.php',      'group' => 'Operations', 'keywords' => 'stock pharmacy medicine batch expiry'],
            ['id' => 'uploads',        'label' => 'Documents',          'icon' => 'folder_open',           'url' => 'uploads.php',        'group' => 'Operations', 'keywords' => 'upload files lab results scans'],
            ['id' => 'wishboard',      'label' => 'Wish board',         'icon' => 'lightbulb',             'url' => 'wishboard.php',      'group' => 'System',     'keywords' => 'feature request idea roadmap suggestion wish'],
            ['id' => 'guide',          'label' => 'User guide',         'icon' => 'menu_book',             'url' => 'user_guide.php',     'group' => 'System',     'keywords' => 'help manual how to tutorial instructions documentation faq training'],
            ['id' => 'settings',       'label' => 'Settings',           'icon' => 'tune',                  'url' => 'settings.php',       'group' => 'System',     'keywords' => 'preferences clinic profile signature'],
            ['id' => 'admin',          'label' => 'Administration',     'icon' => 'admin_panel_settings',  'url' => 'admin.php',          'group' => 'System',     'keywords' => 'users staff audit log email tenants'],
            ['id' => 'developer',      'label' => 'Developer',          'icon' => 'terminal',              'url' => 'developer.php',      'group' => 'System',     'keywords' => 'git redis migrations debug', 'roles' => ['Developer']],
        ];
        if (function_exists('nxCan') && !nxCan('users') && nxCan('settings')) {
            foreach ($items as &$it) { if ($it['id'] === 'admin') $it['url'] = 'admin.php?tab=clinic'; }
            unset($it);
        }
        // Optional modules this clinic has switched off (cosmetic only: access is still decided by role permissions)
        $hiddenNav = function_exists('nxSetting') ? array_filter(explode(',', (string) nxSetting('ui_hidden_nav', ''))) : [];
        return array_values(array_filter($items, function ($i) use ($role, $hiddenNav) {
            if (in_array($i['id'], $hiddenNav, true) && array_key_exists($i['id'], \ClinicFlow\Services\AppearanceSettings::OPTIONAL_NAV)) return false;
            if (!empty($i['roles']) && !in_array($role, $i['roles'], true)) return false;
            // Hide areas this role has no access to in the current clinic
            if ($i['id'] === 'admin' && function_exists('nxCan')) {
                return nxCan('users') || nxCan('settings');
            }
            if (function_exists('nxCan') && defined('NX_PAGE_ACCESS') && isset(NX_PAGE_ACCESS[$i['id']])) {
                return nxCan(NX_PAGE_ACCESS[$i['id']][0], 'view');
            }
            return true;
        }));
    }
}
