const crypto = require('crypto');
const { isMethodOffered } = require('./customers');
const { mysql, psEval } = require('./ps-cli');

/**
 * The stored lists of MONEI payment methods, one entry per API key.
 */
const TABLE = 'ps_monei2_payment_methods';

/**
 * The entry name of an API key.
 */
const sha256 = (value) => crypto.createHash('sha256').update(value).digest('hex');

/**
 * The entry name of the test key that a shop uses. The key itself stays in the container.
 *
 * @param {number} shop - Shop id
 */
const testKeyHash = (shop) =>
    psEval(
        `echo hash('sha256', (string) Configuration::get('MONEI_TEST_API_KEY', null, null, ${shop}));`
    );

/**
 * Store an entry as it is, in place of the one that the key has.
 *
 * @param {string} keyHash - SHA-256 of the API key
 * @param {{list?: object|string|null, answeredAt?: number, result?: string|null, startedAt?: number, nextCallAt?: number}} entry - A string list is stored unchanged
 */
const seedEntry = (
    keyHash,
    { list = null, answeredAt = 0, result = null, startedAt = answeredAt, nextCallAt = 0 }
) => {
    const quote = (value) => (value === null ? 'NULL' : `'${value}'`);
    const storedList = list === null || typeof list === 'string' ? list : JSON.stringify(list);
    mysql(
        `REPLACE INTO ${TABLE} (\`key_hash\`, \`list\`, \`answered_at\`, \`result\`, \`started_at\`, \`next_call_at\`) ` +
            `VALUES ('${keyHash}', ${quote(storedList)}, ${answeredAt}, ${quote(result)}, ${startedAt}, ${nextCallAt});`
    );
};

/**
 * The row of a key, null when there is none.
 */
const readRow = (keyHash) => {
    const row = mysql(
        `SELECT \`list\`, \`answered_at\`, \`result\`, \`started_at\`, \`next_call_at\` FROM ${TABLE} WHERE \`key_hash\` = '${keyHash}';`
    );
    if (row === '') {
        return null;
    }
    const [list, answeredAt, result, startedAt, nextCallAt] = row.split('\t');

    return {
        list: list === 'NULL' ? null : JSON.parse(list),
        answeredAt: Number(answeredAt),
        result,
        startedAt: Number(startedAt),
        nextCallAt: Number(nextCallAt),
    };
};

/**
 * An entry that the checkout would use for 4 more minutes.
 */
const seedFreshEntry = (keyHash, list) => {
    const answeredAt = Math.floor(Date.now() / 1000) - 60;
    seedEntry(keyHash, {
        list,
        answeredAt,
        result: 'methods',
        nextCallAt: answeredAt + 300,
    });

    return readRow(keyHash);
};

/**
 * Give a key that MONEI refuses the methods of the test account, for 1 hour. Without
 * an entry the checkout of such a key shows no MONEI method.
 *
 * @param {string} keyHash - SHA-256 of the API key
 */
const seedAccountMethods = (keyHash) => {
    const answeredAt = Math.floor(Date.now() / 1000);
    const methods = [
        'card',
        'bizum',
        'applePay',
        'googlePay',
        'paypal',
        'multibanco',
        'mbway',
    ].filter(isMethodOffered);
    seedEntry(keyHash, {
        list: { methods, cardBrands: [] },
        answeredAt,
        result: 'methods',
        nextCallAt: answeredAt + 3600,
    });
};

const deleteEntry = (keyHash) => mysql(`DELETE FROM ${TABLE} WHERE \`key_hash\` = '${keyHash}';`);

module.exports = {
    TABLE,
    deleteEntry,
    readRow,
    seedAccountMethods,
    seedEntry,
    seedFreshEntry,
    sha256,
    testKeyHash,
};
