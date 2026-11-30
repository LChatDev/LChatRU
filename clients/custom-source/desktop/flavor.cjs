'use strict';
const fs = require('node:fs');
const path = require('node:path');
const custom = process.env.LCHAT_CUSTOM === '1' || process.argv.includes('--custom')
  || fs.existsSync(path.join(__dirname, 'flavor-custom.json'));
module.exports = custom
  ? { custom: true,  appId: 'su.lbs.lchat.custom.desktop', productName: 'LChat Custom', userDataName: 'LChatCustom', executableName: 'LChatCustom' }
  : { custom: false, appId: 'su.lbs.lchat.desktop',        productName: 'LChat',        userDataName: 'LChat',        executableName: 'LChat' };
