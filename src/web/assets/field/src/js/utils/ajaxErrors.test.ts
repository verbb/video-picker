import { expect, it } from 'vitest';

import { getErrorMessage } from './ajaxErrors.js';

const failure = (data?: unknown) => Object.assign(new Error('Request failed'), { stack: 'Error: Request failed\n    at axios.js:2:1', response: data && { data } });

it('only shows the browser’s stack in Dev Mode', () => {
    const error = failure({ message: 'Unable to find source “wistia”.' });
    expect(getErrorMessage(error)).toMatchObject({ text: 'Unable to find source “wistia”.', trace: '' });
    expect(getErrorMessage(error, true).trace).toBe('Error: Request failed<br>    at axios.js:2:1');
    expect(getErrorMessage(failure())).toMatchObject({ text: 'Error: Request failed', trace: '' });
});

it('shows where the server failed when it says so', () => {
    const error = failure({ message: 'Failed', file: 'Videos.php', line: 12 });
    expect(getErrorMessage(error).trace).toBe('Videos.php:12');
    expect(getErrorMessage(error, true).trace).toBe('Videos.php:12');
});
