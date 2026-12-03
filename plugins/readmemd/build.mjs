import { copyFile, mkdir, writeFile } from 'node:fs/promises'
import { gemoji } from 'gemoji'

await mkdir('assets', { recursive: true })
const aliases = Object.fromEntries(gemoji.flatMap(({ names, emoji }) => names.map(name => [name, emoji])))
await writeFile('assets/emoji.json', JSON.stringify(aliases, null, 2) + '\n')
await copyFile('node_modules/gemoji/license', 'assets/gemoji.LICENSE')
