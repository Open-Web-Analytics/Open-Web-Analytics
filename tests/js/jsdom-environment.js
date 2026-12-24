// The jsdom test environment, on the jsdom version package.json names
// rather than the one jest-environment-jsdom bundles.
const BaseJSDOMEnvironment = require('@jest/environment-jsdom-abstract').default;
const jsdom = require('jsdom');

class JSDOMEnvironment extends BaseJSDOMEnvironment {

    constructor(config, context) {
        super(config, context, jsdom);
    }
}

module.exports = JSDOMEnvironment;
