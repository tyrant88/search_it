(function (jQuery) {
    jQuery(document).ready(function () {


        // ajax request for sample-text
        jQuery('#search_it_highlight').change(function () {
            jQuery.get('index.php?page=search_it&ajax=sample&type=' + jQuery('#search_it_highlight').val(), {}, function (data) {
                jQuery('#search_it_sample').html(data);
            });
        });


        // working off the indexing queue on the queue page
        var queueWork = jQuery('#search_it_queue_work');
        if (queueWork.length) {
            var queueStop = false;
            var queueTotals = {done: 0, failed: 0};
            var queueStartOpen = parseInt(queueWork.data('open'), 10) || 0;

            var queueStatus = function (text) {
                queueWork.find('.search_it_queue_work_status').text(text);
            };
            var queueFinish = function () {
                // show the result in the tables of the page, together with what has been done
                var url = window.location.href.replace(/#.*$/, '').replace(/&(do|entry|worked_done|worked_failed)=[^&]*/g, '');
                window.location.href = url + '&worked_done=' + queueTotals.done + '&worked_failed=' + queueTotals.failed;
            };
            var queueStep = function () {
                if (queueStop) {
                    queueFinish();
                    return;
                }
                jQuery.ajax({url: queueWork.data('url'), method: 'POST', dataType: 'json'}).done(function (data) {
                    queueTotals.done += data.done;
                    queueTotals.failed += data.failed;

                    var total = Math.max(queueStartOpen, queueTotals.done + data.open);
                    var percent = total > 0 ? Math.floor((total - data.open) / total * 100) : 100;
                    queueWork.find('.progress-bar').css('width', percent + '%').text(percent + '%');

                    var text = queueWork.data('text-progress')
                        .replace('{done}', queueTotals.done)
                        .replace('{failed}', queueTotals.failed)
                        .replace('{open}', data.open);
                    if (!data.started) {
                        text = queueWork.data('text-busy') + ' ' + text;
                    }
                    queueStatus(text);

                    if (!data.started && data.open > 0) {
                        // another worker is running, keep watching
                        window.setTimeout(queueStep, 3000);
                    } else if (data.due) {
                        queueStep();
                    } else {
                        if (data.open > 0) {
                            queueStatus(text + ' ' + queueWork.data('text-waiting'));
                        }
                        window.setTimeout(queueFinish, 1500);
                    }
                }).fail(function () {
                    queueStatus(queueWork.data('text-error'));
                    jQuery('#search_it_queue_work_stop').hide();
                });
            };

            jQuery('#search_it_queue_work_start').on('click', function () {
                jQuery(this).prop('disabled', true);
                jQuery('#search_it_queue_work_stop').show();
                queueWork.show();
                queueStep();
            });
            jQuery('#search_it_queue_work_stop').on('click', function () {
                queueStop = true;
                jQuery(this).prop('disabled', true);
            });
        }


        // open datebase tables
        var active_tables = jQuery();
        jQuery('.include_checkboxes').each(function (i, elem) {
            if (jQuery('.checkbox input:checked', elem).length > 0) {
                active_tables = active_tables.add(jQuery('header', elem));
            }
        });
        jQuery.each(active_tables, function (i, elem) {
                var pe = jQuery(elem).parent();
                pe.removeClass('panel-info');
                pe.addClass('panel-edit');
            }
        );
        active_tables.click();


    });
})(jQuery);
