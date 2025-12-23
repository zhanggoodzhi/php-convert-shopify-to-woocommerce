jQuery(document).ready(function($) {
    $('#shopify_csv').on('change', function() {
        var fileName = $(this).val().split('\\').pop();
        if (fileName) {
            alert('Selected file: ' + fileName);
        }
    });
    
    $('form').on('submit', function() {
        $(this).find('.button-primary').prop('disabled', true).val('Converting...');
    });
});