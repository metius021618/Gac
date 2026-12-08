/**
 * Utilidades compartidas del modal de email (consulta / hogar).
 */
(function (global) {
    'use strict';

    function setNetflixMetaRow(rowId, valueId, value) {
        var row = document.getElementById(rowId);
        var el = document.getElementById(valueId);
        if (!row || !el) return;
        if (value) {
            el.textContent = value;
            row.classList.remove('hidden');
        } else {
            el.textContent = '-';
            row.classList.add('hidden');
        }
    }

    function fillNetflixMeta(data) {
        var slug = String(data.platform_slug || data.platform || '').toLowerCase();
        var isNetflix = slug === 'netflix' || slug.indexOf('netflix') !== -1 || slug === 'hogar' || slug === 'modo viaje';
        if (!isNetflix) {
            setNetflixMetaRow('emailModalIpLocationRow', 'emailModalIpLocation', null);
            setNetflixMetaRow('emailModalIpRow', 'emailModalIp', null);
            return;
        }

        var ipLocation = data.netflix_ip_location || null;
        if (!ipLocation && (data.netflix_country_flag || data.netflix_country_code || data.netflix_country_name)) {
            ipLocation = [data.netflix_country_flag, data.netflix_country_code, data.netflix_country_name]
                .filter(Boolean)
                .join(' · ')
                .replace(' · · ', ' · ');
            if (data.netflix_country_flag && data.netflix_country_code && data.netflix_country_name) {
                ipLocation = data.netflix_country_flag + ' ' + data.netflix_country_code + ' · ' + data.netflix_country_name;
            }
        }

        setNetflixMetaRow('emailModalIpLocationRow', 'emailModalIpLocation', ipLocation);
        setNetflixMetaRow('emailModalIpRow', 'emailModalIp', data.netflix_ip || null);
    }

    /**
     * Congela GIFs animados (p. ej. palomitas/checks) dibujando el primer frame en canvas.
     */
    function freezeAnimatedImages(container) {
        if (!container) return;
        var imgs = container.querySelectorAll('img');
        imgs.forEach(function (img) {
            var src = img.currentSrc || img.src || '';
            if (!src || !/\.gif($|\?|#)/i.test(src)) return;
            if (img.dataset.frozenGif === '1') return;

            var freeze = function () {
                try {
                    var canvas = document.createElement('canvas');
                    var w = img.naturalWidth || img.width || 0;
                    var h = img.naturalHeight || img.height || 0;
                    if (!w || !h) return;
                    canvas.width = w;
                    canvas.height = h;
                    var ctx = canvas.getContext('2d');
                    if (!ctx) return;
                    ctx.drawImage(img, 0, 0, w, h);
                    var staticUrl = canvas.toDataURL('image/png');
                    img.src = staticUrl;
                    img.dataset.frozenGif = '1';
                    img.removeAttribute('srcset');
                } catch (e) {
                    // cross-origin u otros bloqueos: dejar original
                }
            };

            if (img.complete && img.naturalWidth) {
                freeze();
            } else {
                img.addEventListener('load', freeze, { once: true });
            }
        });
    }

    function renderEmailBody(modalBody, emailBody) {
        if (!modalBody || !emailBody) return;
        var raw = String(emailBody);
        var isHTML = raw.trim().charAt(0) === '<';
        modalBody.innerHTML = isHTML ? raw : raw.replace(/\n/g, '<br>');
        freezeAnimatedImages(modalBody);
    }

    global.GacEmailModal = {
        fillNetflixMeta: fillNetflixMeta,
        freezeAnimatedImages: freezeAnimatedImages,
        renderEmailBody: renderEmailBody
    };
})(window);
