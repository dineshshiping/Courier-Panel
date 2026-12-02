<?php
/** पेज का निचला हिस्सा + JS फाइलें ($GLOBALS['page_scripts']) */
declare(strict_types=1);
?>
    </main>
</div>
<script src="<?= e(asset('assets/js/app.js')) ?>"></script>
<?php foreach ((array) ($GLOBALS['page_scripts'] ?? []) as $__js): ?>
<script src="<?= e(asset('assets/js/' . $__js)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
