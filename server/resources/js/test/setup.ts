import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';

// jsdom has no layout: give elements the calls the pages make.
Element.prototype.scrollIntoView = function scrollIntoView() {};

afterEach(() => {
    cleanup();
});
