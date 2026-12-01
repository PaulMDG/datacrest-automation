<?php /* Searchable dropdowns (Select2, already loaded by the site's admin layout) for every list inside the module's pages only. */ ?>
<style>
    .dc-auto .select2-container { max-width: 100%; }
    .dc-auto .select2-container .select2-selection--single { height: 34px; border-color: #ccc; }
    .dc-auto .select2-container .select2-selection--single .select2-selection__rendered { line-height: 32px; }
    .dc-auto .select2-container .select2-selection--single .select2-selection__arrow { height: 32px; }
    .dc-auto .form-inline .select2-container, .dc-auto .input-sm + .select2-container { vertical-align: middle; }
    .dc-auto .input-sm + .select2-container .select2-selection--single { height: 30px; font-size: 12px; }
    .dc-auto .input-sm + .select2-container .select2-selection__rendered { line-height: 28px; }
    .dc-auto .input-sm + .select2-container .select2-selection__arrow { height: 28px; }
</style>
<script>
    (function () {
        function start() {
            var $ = window.jQuery;
            if (!$ || !$.fn || !$.fn.select2) { return; } // the page still works with plain dropdowns
            $('.dc-auto select').not('.select2-hidden-accessible, .no-select2').each(function () {
                var $s = $(this), inline = $s.closest('.form-inline').length > 0 || $s.hasClass('input-sm');
                $s.select2({
                    width: inline ? 'resolve' : '100%',
                    dropdownAutoWidth: inline,
                    minimumResultsForSearch: 8,           // a search box only on longer lists (areas, users, actions)
                    placeholder: $s.find('option[value=""]').first().text() || undefined,
                    allowClear: false
                });
            });
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
    })();
</script>
