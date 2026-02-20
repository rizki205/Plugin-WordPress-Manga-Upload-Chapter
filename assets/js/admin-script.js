/**
 * Manga Chapter Uploader - Admin JS
 * Upload/Bulk logic is now INLINE in PHP pages.
 * This file only handles: quality slider, settings page DB buttons.
 */
jQuery(document).ready(function($) {

    // FIX #9: Guard — jika mcu_ajax tidak terdefinisi (mis. script dimuat di halaman yang salah),
    // hentikan eksekusi lebih lanjut agar tidak throw ReferenceError.
    if (typeof mcu_ajax === 'undefined') {
        console.warn('[MCU] mcu_ajax is not defined. Admin scripts will not run.');
        return;
    }

    // FIX #8: Sync nilai slider saat halaman pertama dimuat, bukan hanya saat input
    var $slider = $('#mcu-quality');
    if ($slider.length) {
        $('#mcu-quality-val').text($slider.val() + '%');
    }

    // Quality slider on upload page (if present)
    $(document).on('input', '#mcu-quality', function() {
        var v = $(this).val();
        $('#mcu-quality-val').text(v + '%');
    });

    // Settings page: Optimize Tables
    $('#btn-optimize-tables').on('click', function() {
        if (!confirm('Optimize database tables?')) return;
        var $s = $('#db-action-result').text('Working...');
        $.post(mcu_ajax.ajax_url, { action: 'mcu_optimize_tables', nonce: mcu_ajax.nonce })
            .done(function(r) { $s.text(r.success ? r.data : 'Error: ' + r.data); })
            .fail(function() { $s.text('Request failed. Check your network connection.'); });
    });

    // Settings page: Cleanup Temp
    $('#btn-cleanup-temp').on('click', function() {
        if (!confirm('Delete all temporary files?')) return;
        var $s = $('#db-action-result').text('Working...');
        $.post(mcu_ajax.ajax_url, { action: 'mcu_cleanup_temp', nonce: mcu_ajax.nonce })
            .done(function(r) { $s.text(r.success ? r.data : 'Error: ' + r.data); })
            .fail(function() { $s.text('Request failed. Check your network connection.'); });
    });

});
