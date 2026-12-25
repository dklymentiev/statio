#!/usr/bin/env node
// Writes dashboard/app/icons.js: the shapes of the Lucide icons the admin uses, and no others.
//   node scripts/icons.js path/to/lucide.js
const fs = require('fs'), path = require('path'), dir = path.join(__dirname, '../dashboard/app')
const file = path.resolve(process.argv[2]), all = require(file).icons, version = /lucide v([\d.]+)/.exec(fs.readFileSync(file, 'utf8'))[1]
const code = fs.readdirSync(dir).filter(f => f.endsWith('.js') && f !== 'icons.js').map(f => fs.readFileSync(path.join(dir, f), 'utf8')).join('\n')
const used = Object.keys(all).filter(n => new RegExp(`'${n}'`).test(code)).sort()
const shape = n => Array.isArray(all[n][0]) ? all[n] : all[n][2]
fs.writeFileSync(path.join(dir, 'icons.js'), `// Lucide ${version}, ISC licence, see icons-LICENSE.txt. Written by scripts/icons.js, do not edit.\nexport const ICONS = {\n${used.map(n => `  ${n}: ${JSON.stringify(shape(n))},`).join('\n')}\n}\n`)
console.log(used.join(' '))
