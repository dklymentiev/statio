// Draws the pages the server writes, once before the walk. PHP is the command that runs it from the root of the repo.
const { execSync } = require('child_process'), fs = require('fs'), path = require('path')
module.exports = () => {
  const to = path.join(__dirname, '.pages.json'), mine = to + process.pid // two parts of the walk may draw at once
  fs.writeFileSync(mine, execSync((process.env.PHP || 'php') + ' tests/ui/pages.php', { cwd: path.join(__dirname, '../..'), maxBuffer: 1e8 }))
  fs.renameSync(mine, to)
}
