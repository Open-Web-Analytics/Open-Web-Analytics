// The reporting bundle calls jQuery(...) at load. Same interop fix as the other
// reporting specs: babel-jest's wildcard namespace is not callable, so mark the
// real jQuery as an ES module.
jest.mock('jquery', () => {
    const jq = jest.requireActual('jquery');
    jq.__esModule = true;
    return jq;
});

import { OWA } from '../../../modules/Base/src/reporting/owa.format.js';

const fs = require('fs');
const path = require('path');

/**
 * The reporting bundle's own URLs carry bare parameter names.
 *
 *   OWA's OWN admin/reporting URLs carry bare names: OWA owns the entire query
 *   string. nsAll() prefixes with owa_, a constant, not a setting.
 */
describe('the reporting bundle keeps the wire namespace out of its own URLs', () => {

    afterEach(() => {
        delete OWA.config.ns;
    });

    test('the prefix is owa_ whatever the config says, and there is no app namespace', () => {
        expect('ns' in OWA.config).toBe(false);
        OWA.setOption('ns', 'xy_');
        expect(OWA.util.nsAll({ do: 'base.reportDashboard' })).toEqual({ owa_do: 'base.reportDashboard' });
        expect('app_ns' in OWA.config).toBe(false);
        expect(OWA.util.appNs).toBeUndefined();
    });

    /**
     * No URL carries a report query: a query is an object, posted as JSON
     * (OWA.reportQuery). So no script puts a query's part on a URL, under
     * either name, and none hardcodes the wire prefix.
     */
    describe('no script puts a report query on a URL', () => {

        const PARTS = ['metrics', 'dimensions', 'sort', 'segment', 'dimensionFilters', 'metricFilters'];

        function sources(dir) {
            return fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
                const at = path.join(dir, e.name);
                if (e.isDirectory()) {
                    return e.name === 'dist' || e.name === 'node_modules' ? [] : sources(at);
                }
                return e.name.endsWith('.js') ? [at] : [];
            });
        }

        const modules = path.join(__dirname, '../../../modules');
        const files = fs.readdirSync(modules)
            .map((m) => path.join(modules, m, 'src'))
            .filter((d) => fs.existsSync(d))
            .flatMap(sources);

        const names = '(?:owa_)?(?:' + PARTS.join('|') + ')';
        // A query part set on a URL's parameters, or written into a query string.
        const ON_URL = new RegExp(
            "searchParams\\.(?:set|append)\\(\\s*['\"]" + names + "['\"]"
            + "|['\"][?&]" + names + "=", 'g');
        const HARDCODED = /searchParams\.(?:get|set|delete|has)\(\s*'owa_|'owa_do=|'&owa_/g;

        test('the scans can actually fail', () => {
            expect("url.searchParams.set( 'dimensionFilters', x )").toMatch(ON_URL);
            expect("url.searchParams.append('owa_metrics', x)").toMatch(ON_URL);
            expect("'&sort=' + x").toMatch(ON_URL);
            expect("url.searchParams.set('owa_sort', x)").toMatch(HARDCODED);
            expect(files.length).toBeGreaterThan(10);
        });

        test.each(files.map((f) => [path.relative(modules, f), f]))('%s', (name, file) => {
            const src = fs.readFileSync(file, 'utf8');

            expect(src.match(ON_URL)).toBeNull();
        });

        test('the results explorer hardcodes no wire prefix', () => {
            const src = fs.readFileSync(path.join(modules, 'Base/src/reporting/owa.resultSetExplorer.js'), 'utf8');

            expect(src.match(HARDCODED)).toBeNull();
            expect(src).not.toContain('appNs');
        });
    });
});
