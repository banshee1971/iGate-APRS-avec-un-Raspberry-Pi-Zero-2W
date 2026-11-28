// Groupes de favoris partagés par la carte et la liste des paquets.
// Gardés dans ce navigateur (localStorage) : { "Club": ["VE2ABC-9", "VE2XYZ*"] }.
// « VE2XYZ* » = toutes les stations de VE2XYZ (VE2XYZ, VE2XYZ-7, VE2XYZ-9...).
window.AprsGroups = (function () {
    var PREFIX = 'aprs_map_';   // mêmes clés que la carte (web/lib/map_tracker.php)
    function get(k, d) {
        try { var v = localStorage.getItem(PREFIX + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; }
    }
    function set(k, v) {
        try { localStorage.setItem(PREFIX + k, JSON.stringify(v)); } catch (e) {}
    }
    function all() { var g = get('groups', {}); return (g && typeof g === 'object') ? g : {}; }
    return {
        get: get,
        set: set,
        all: all,
        save: function (groups) { set('groups', groups); },
        names: function () { return Object.keys(all()).sort(); },
        active: function () { var a = get('active', ''); return (a && all()[a]) ? a : ''; },
        setActive: function (name) { set('active', name || ''); },
        norm: function (c) { return String(c || '').toUpperCase().replace(/\s+/g, ''); },
        valid: function (c) { return /^[A-Z0-9]{1,9}(-[A-Z0-9]{1,2})?\*?$/.test(c); },
        matches: function (call, list) {
            for (var i = 0; i < (list || []).length; i++) {
                var m = list[i];
                if (m.slice(-1) === '*' ? call.indexOf(m.slice(0, -1)) === 0 : call === m) return true;
            }
            return false;
        }
    };
})();
