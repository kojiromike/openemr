/**
 * The eye form shows a drawing from a prior visit through
 * controller.php?document&retrieve. The legacy controller hands the query
 * values to C_Document::retrieve_action() by position, so the URL has to list
 * patient_id, document_id and as_file in the order of that method's parameters.
 *
 * Run with: npm run test:js -- tests/js/eye-mag-prior-canvas.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../interface/forms/eye_mag/js/eye_base.php'),
    'utf8'
);

const start = source.indexOf('function show_PRIOR_CANVAS_section(');
const end = source.indexOf('\n}\n', start);

// The function's only PHP is translated text; swap it for a fixed string so the JS can run.
const functionSource = source.slice(start, end + 2).replace(/<\?php[\s\S]*?\?>/g, 'text');

function showPriorCanvas(pid, documentId) {
    const written = {};
    const element = (selector) => ({
        val: () => (selector === '#pid' ? pid : ''),
        addClass: () => element(selector),
        removeClass: () => element(selector),
        html: (markup) => {
            written[selector] = markup;
            return element(selector);
        },
    });
    const show = new Function('$', 'base', functionSource + '\nreturn show_PRIOR_CANVAS_section;')(
        element,
        '/openemr'
    );
    show('ANTSEG', documentId);
    const markup = written['#ANTSEG_olddrawing'];
    return markup.match(/<img src='([^']+)'/)[1];
}

describe('show_PRIOR_CANVAS_section', () => {
    test('finds the function in eye_base.php', () => {
        expect(start).toBeGreaterThan(-1);
        expect(end).toBeGreaterThan(start);
    });

    test('lists the query values in retrieve_action() parameter order', () => {
        const url = showPriorCanvas('7', '42');
        const [route, query] = url.split('?');

        expect(route).toBe('/openemr/controller.php');
        // controller.php drops the controller and action keys, then passes the rest by position.
        const positional = [...new URLSearchParams(query)].slice(2);
        expect(positional).toEqual([
            ['patient_id', '7'],
            ['document_id', '42'],
            ['as_file', 'false'],
        ]);
    });
});
