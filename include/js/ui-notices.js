$.toastPopup = function(options) {
    var fixedOptions = {
        stack: 50,
        textAlign: 'left',
        allowToastClose: true,
        position: 'bottom-center',
        showHideTransition: 'fade',
		afterHidden: function (toast) {
			const wrapper = toast.closest('.jq-toast-wrap');
			toast.remove();
			if (!wrapper.children('.jq-toast-single').length) {
				wrapper.remove();
			}
		}
    }

    var defaultOptions = {
        text: "No text was set, please check the usage of showToast",
        hideAfter: false,
        loader: true,
    }

    if (options === undefined) {
        options = {};
    } else if (typeof options === "string" || options instanceof String) {
        options = {
            text: String(options)
        };
    }

    const toastOptions = $.extend(defaultOptions, options, fixedOptions);
    return $.toast(toastOptions);
}

var PopupWarning = function(message, heading, currentToast) {
    return $.toastPopup({
        text: message,
        heading: heading,
        icon: 'warning',
		hideAfter: 20000,
    }, currentToast);
}

var PopupUnknown = function(message, heading, currentToast) {
    return $.toastPopup({
        text: message,
        heading: heading,
        icon: 'info',
		hideAfter: false,
    }, currentToast);
}

var PopupError = function(message, heading, currentToast) {
    return $.toastPopup({
        text: message,
        heading: heading,
        icon: 'error',
        hideAfter: false,
    }, currentToast);
}

var PopupNotice = function(message, heading, currentToast) {
    return $.toastPopup({
        text: message,
        heading: heading,
        icon: 'success',
		hideAfter: 10000,
    }, currentToast);
}
