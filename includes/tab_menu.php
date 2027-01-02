<?php
/**
 * Phone version of a tab bar: one full-width selector showing the current view, opening a list of all of them.
 * The wide tab bar stays for tablets and desktops; CSS swaps the two below 768px.
 *
 * @param array<string,array{0:string,1:string,2:string,3?:mixed}> $items key => [label, material icon, href, optional badge]
 */
if (!function_exists('nxTabMenu')) {
    function nxTabMenu(array $items, string $active, string $ariaLabel): void
    {
        if (!isset($items[$active])) $active = (string) array_key_first($items);
        [$curLabel, $curIcon] = $items[$active];
        ?>
<details class="nx-tabmenu mb-5">
    <summary aria-label="<?= htmlspecialchars($ariaLabel) ?>: <?= htmlspecialchars($curLabel) ?>">
        <span class="material-symbols-outlined" aria-hidden="true"><?= htmlspecialchars($curIcon) ?></span>
        <span class="nx-tabmenu-cur"><?= htmlspecialchars($curLabel) ?></span>
        <span class="material-symbols-outlined nx-tabmenu-chev" aria-hidden="true">expand_more</span>
    </summary>
    <nav class="nx-tabmenu-list" aria-label="<?= htmlspecialchars($ariaLabel) ?>">
        <?php foreach ($items as $key => $it):
            [$label, $icon, $href] = $it; $badge = $it[3] ?? null; $on = $key === $active; ?>
            <a href="<?= htmlspecialchars($href) ?>" <?= $on ? 'aria-current="page"' : '' ?>>
                <span class="material-symbols-outlined" aria-hidden="true"><?= htmlspecialchars($icon) ?></span>
                <span class="nx-tabmenu-label"><?= htmlspecialchars($label) ?></span>
                <?php if ($badge): ?><span class="nx-tabmenu-badge"><?= htmlspecialchars((string) $badge) ?></span><?php endif; ?>
                <?php if ($on): ?><span class="material-symbols-outlined nx-tabmenu-tick" aria-hidden="true">check</span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
</details>
        <?php
    }
}
