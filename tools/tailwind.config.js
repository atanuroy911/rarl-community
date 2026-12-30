// Used by tools/build-css.sh. The settings themselves live in styles.php.
const {execFileSync} = require('child_process'), path = require('path');
const root = path.join(__dirname, '..').replace(/\\/g, '/');
const admin = process.env.RARL_CSS === 'admin';
const c = JSON.parse(execFileSync('php', ['-r', `require '${root}/brand.php'; require '${root}/styles.php'; echo json_encode(tailwindConfig(${admin}));`], {encoding: 'utf8'}));
c.safelist = (c.safelist || []).map(s => ({pattern: new RegExp(s.pattern)}));
c.content = ['*.php', 'admin/*.php', 'assets/*.js', 'libs/*.php'].map(g => `${root}/${g}`);
module.exports = c;
