<?php
/** किसी record का बदलाव इतिहास (इससे पहले $history = audit_history(...)) */
declare(strict_types=1);
?>
<?php if (!$history): ?>
    <p class="muted">अभी कोई इतिहास नहीं है।</p>
<?php else: ?>
<div class="table-wrap">
<table class="table responsive audit-table">
    <thead><tr><th>समय</th><th>किसने</th><th>क्या</th><th>बदलाव</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): ?>
        <tr>
            <td data-label="समय"><?= e(fmt_dt($h['created_at'])) ?></td>
            <td data-label="किसने"><?= e($h['actor_name']) ?> <small class="muted">(<?= e($h['actor_type']) ?> / <?= e($h['source']) ?>)</small></td>
            <td data-label="क्या"><span class="badge a-<?= e($h['action']) ?>"><?= e(audit_action_label($h['action'])) ?></span><?php if ($h['note']): ?><br><small class="muted"><?= e($h['note']) ?></small><?php endif; ?></td>
            <td data-label="बदलाव"><?= audit_changes_html($h['changes'], $h['action']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
