// Runs the conformance suite and compares the failures with the known limitations of the event stores.
// A limitation that is gone fails the run, too, so that this list stays correct.

import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const [, , repository, url] = process.argv;
const { run } = await import(pathToFileURL(resolve(repository, 'conformance/src/run.js')).href);

// Tag of dcb-eventstore only allows letters, digits, "-", "_" and ":"
const always = ['type and tags are returned'];
const binary = 'binary event data is returned unchanged';
const defaults = 'the default content types are accepted and may be left out';
const exact = 'types and tags match exactly';
// all others are limitations of dcb-eventstore-doctrine 7.0
const known = {
  sqlite: [],
  // replaces invalid UTF-8 in event data, compares event types case-insensitively
  mariadb: [binary, exact],
  // rejects invalid UTF-8 in event data, compares event types case-insensitively
  mysql: [binary, defaults, exact],
  // cuts event data at a NUL byte, rejects invalid UTF-8
  pgsql: ['event data is returned unchanged', binary, defaults],
};
const database = process.env.DCB_TEST_DATABASE ?? 'sqlite';
const expected = [...always, ...known[database]];

const { results } = await run({ url, token: 'secret' });
let unexpected = 0;
for (const { name, status, reason } of results) {
  const isKnown = expected.includes(name);
  const ok = isKnown ? status === 'failed' : status !== 'failed';
  if (!ok) unexpected++;
  console.log(`${ok ? ' ' : '!'} ${isKnown && ok ? 'known limitation' : status}: ${name}${ok ? '' : ` ${reason ?? '(expected to fail)'}`}`);
}
const count = (status) => results.filter((result) => result.status === status).length;
console.log(`\n${database}: ${count('passed')} passed, ${count('failed')} failed (${unexpected} unexpected), ${count('skipped')} skipped`);
process.exit(unexpected === 0 && count('passed') > 0 ? 0 : 1);
