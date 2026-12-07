import { expect, test } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

// #9166: these endpoints passed a missing id to functions that require an int
// and ended in an uncaught TypeError. A missing id is now graph 0, which does
// not exist: the fixture user sees no graphs and is refused, and a user who
// sees some gets an empty result.
const withoutGraphId: Record<string, (body: string) => void> = {
	'graph_image.php': body => expect(body.trim()).toBe('GRAPH ACCESS DENIED'),
	'graph_json.php': body => expect(JSON.parse(body).local_graph_id).toBe(0),
	'graph_xport.php': body => expect(body).toContain('Graph export returned no data'),
};

for (const [endpoint, expectRefusal] of Object.entries(withoutGraphId)) {
	test(`${endpoint} refuses a request without a graph id`, async ({ page }) => {
		await loginFixtureUser(page);

		const response = await page.request.get(`/${endpoint}`);
		const body = await response.text();

		expect(response.status()).toBe(200);
		expect(body).not.toContain('TypeError');
		expect(body).not.toContain('Fatal error');
		expectRefusal(body);
	});
}

// #9167: the notice was printed before the page that displays it, and called a
// function that no longer exists. The e2e stack has no packaging key.
test('the Packaging page opened directly explains that a key is required', async ({ page }) => {
	const errors: string[] = [];
	page.on('pageerror', error => errors.push(error.message));
	await loginFixtureUser(page);

	await page.goto('/package.php');

	const notice = page.locator('.cactiSessionMessageDialog');
	await expect(notice).toContainText('Key Generation Required to Use Tool');
	await expect(notice).toContainText('Packaging Key Information Not Found');
	await expect(notice).toContainText('genkey.php');
	expect(errors).toEqual([]);
});
