/**
 * Playwright global teardown for the Free E2E suite.
 *
 * The suite disables Pro's version-control lock so the Free UI renders its
 * unlocked state. Restore the default after the workers finish.
 */
const { restoreVersionLock } = require( './helpers/wp' );

module.exports = async () => {
	restoreVersionLock();
};
