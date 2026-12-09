// Scrapes the lego DNS provider documentation and generates
// sql/providers_seed.sql (acme_providers + acme_provider_parameters).
//
// Usage (from the project root, Node 22+):
//   node tools/fetch-lego-providers.mjs
//
// Pages are cached in /tmp/lego-dns-cache (override with CACHE_DIR), so
// re-runs only fetch what is missing. The generated file is idempotent:
// it upserts providers by code and parameters by (provider, name).
//
// The documentation does not flag secret values: is_secret is a heuristic
// based on the variable name (tokens/keys/passwords are secret, settings
// such as TTL, timeout, endpoint, region or zone are not).

import fs from 'node:fs/promises'
import path from 'node:path'

const BASE_URL = 'https://go-acme.github.io/lego/dns'
const CACHE_DIR = process.env.CACHE_DIR || '/tmp/lego-dns-cache'
const OUTPUT = process.env.OUTPUT || 'sql/providers_seed.sql'
const CONCURRENCY = 8

// --- helpers -----------------------------------------------------------------

function decodeEntities(text) {
  return text
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&#x([0-9a-f]+);/gi, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
    .replace(/&#([0-9]+);/g, (_, dec) => String.fromCodePoint(parseInt(dec, 10)))
}

function stripTags(html) {
  return decodeEntities(html.replace(/<[^>]*>/g, '')).replace(/\s+/g, ' ').trim()
}

function sqlString(value) {
  return `'${value.replaceAll("'", "''")}'`
}

async function fetchPage(url) {
  const cacheFile = path.join(CACHE_DIR, url.replace(/[^a-z0-9]+/gi, '_'))
  try {
    return await fs.readFile(cacheFile, 'utf8')
  } catch {
    // not cached yet
  }

  let lastError
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const response = await fetch(url)
      if (!response.ok) throw new Error(`HTTP ${response.status} for ${url}`)
      const html = await response.text()
      await fs.mkdir(CACHE_DIR, { recursive: true })
      await fs.writeFile(cacheFile, html)
      return html
    } catch (error) {
      lastError = error
      await new Promise((resolve) => setTimeout(resolve, 500 * attempt))
    }
  }
  throw lastError
}

async function mapPool(items, concurrency, worker) {
  const results = new Array(items.length)
  let next = 0
  async function run() {
    while (next < items.length) {
      const index = next++
      results[index] = await worker(items[index], index)
    }
  }
  await Promise.all(Array.from({ length: Math.min(concurrency, items.length) }, run))
  return results
}

// --- parsing -----------------------------------------------------------------

const SECRET_WORDS = new Set(['TOKEN', 'SECRET', 'SECRETKEY', 'PASSWORD', 'PASSWD', 'KEY', 'APIKEY', 'ACCESSKEY', 'CREDENTIAL', 'CREDENTIALS'])
const NON_SECRET_WORDS = new Set(['FILE', 'PATH', 'DIR', 'URL', 'URI', 'ENDPOINT'])

function containsWord(words, dictionary) {
  return words.some((word) => dictionary.has(word) || (word.endsWith('S') && dictionary.has(word.slice(0, -1))))
}

function isSecret(name) {
  const words = name.split('_')
  return containsWord(words, SECRET_WORDS) && !containsWord(words, NON_SECRET_WORDS)
}

function parseIndex(html) {
  const providers = []
  const rowPattern = /<tr>\s*<td>\s*<a href="\/lego\/dns\/([a-z0-9]+)\/">([^<]*)<\/a>\s*<\/td>[\s\S]*?<td>\s*<code>([a-z0-9]+)<\/code>\s*<\/td>/g

  for (const match of html.matchAll(rowPattern)) {
    const [, hrefCode, rawName, cliCode] = match
    if (hrefCode !== cliCode) {
      console.warn(`index: href code "${hrefCode}" differs from CLI code "${cliCode}"`)
    }
    providers.push({ code: cliCode, name: stripTags(rawName) })
  }

  return providers
}

function parseProviderPage(html, code) {
  const titleMatch = html.match(/<h1[^>]*>([\s\S]*?)<\/h1>/)
  const name = titleMatch ? stripTags(titleMatch[1]) : code

  // Split the page on h2 headings and keep the wanted sections.
  const sections = new Map()
  const h2Pattern = /<h2 id="([^"]+)"[^>]*>[\s\S]*?<\/h2>/g
  const headings = [...html.matchAll(h2Pattern)]

  for (let i = 0; i < headings.length; i++) {
    const id = headings[i][1]
    const start = headings[i].index + headings[i][0].length
    const end = i + 1 < headings.length ? headings[i + 1].index : html.length
    sections.set(id, html.slice(start, end))
  }

  const parameters = new Map()
  const sectionsToRead = [
    ['credentials', true],
    ['additional-configuration', false],
  ]

  for (const [sectionId, requiredByDefault] of sectionsToRead) {
    const section = sections.get(sectionId)
    if (!section) continue

    const rowPattern = /<tr>\s*<td>\s*<code>([^<]+)<\/code>\s*<\/td>\s*<td>([\s\S]*?)<\/td>\s*<\/tr>/g
    for (const match of section.matchAll(rowPattern)) {
      const parameterName = decodeEntities(match[1]).trim()
      const description = stripTags(match[2])
      const required = requiredByDefault && !/\boptional\b/i.test(description)

      const existing = parameters.get(parameterName)
      if (existing) {
        existing.required ||= required
      } else {
        parameters.set(parameterName, {
          name: parameterName,
          required,
          is_secret: isSecret(parameterName),
        })
      }
    }
  }

  return { code, name, parameters: [...parameters.values()].sort((a, b) => a.name.localeCompare(b.name)) }
}

// --- main --------------------------------------------------------------------

const indexHtml = await fetchPage(`${BASE_URL}/index.html`)
const indexProviders = parseIndex(indexHtml)
console.log(`index: ${indexProviders.length} providers`)

const providers = await mapPool(indexProviders, CONCURRENCY, async ({ code, name }) => {
  try {
    const html = await fetchPage(`${BASE_URL}/${code}/index.html`)
    const parsed = parseProviderPage(html, code)
    // Prefer the name from the provider page, fall back to the index.
    if (!parsed.name) parsed.name = name
    return parsed
  } catch (error) {
    console.warn(`failed to fetch ${code}: ${error.message}`)
    return { code, name, parameters: [] }
  }
})

providers.sort((a, b) => a.code.localeCompare(b.code))

// providers.name is UNIQUE: disambiguate duplicates with the code.
const names = new Map()
for (const provider of providers) {
  names.set(provider.name, (names.get(provider.name) ?? 0) + 1)
}
for (const provider of providers) {
  if (names.get(provider.name) > 1) {
    provider.name = `${provider.name} (${provider.code})`
  }
}

const allParameters = providers.flatMap((provider) => provider.parameters.map((parameter) => ({ ...parameter, code: provider.code })))
const secretCount = allParameters.filter((parameter) => parameter.is_secret).length

const providerValues = providers
  .map((provider) => `  (${sqlString(provider.code)}, ${sqlString(provider.name)})`)
  .join(',\n')

const parameterValues = allParameters
  .map(
    (parameter) =>
      `  (${sqlString(parameter.code)}, ${sqlString(parameter.name)}, ${parameter.is_secret}, ${parameter.required})`,
  )
  .join(',\n')

const sql = `-- Generated from ${BASE_URL}/ by tools/fetch-lego-providers.mjs on ${new Date().toISOString().slice(0, 10)}.
-- Do not edit by hand: re-run the script to refresh the data.
-- is_secret is a heuristic (the documentation does not flag secret values).

BEGIN;

INSERT INTO acme_providers (code, name) VALUES
${providerValues}
ON CONFLICT (code) DO UPDATE SET name = EXCLUDED.name;

INSERT INTO acme_provider_parameters (provider_id, name, is_secret, required)
SELECT p.id, v.name, v.is_secret, v.required
FROM (VALUES
${parameterValues}
) AS v (code, name, is_secret, required)
JOIN acme_providers p ON p.code = v.code
ON CONFLICT (provider_id, name) DO UPDATE
SET is_secret = EXCLUDED.is_secret, required = EXCLUDED.required;

COMMIT;
`

await fs.writeFile(OUTPUT, sql)

const empty = providers.filter((provider) => provider.parameters.length === 0)
console.log(`providers: ${providers.length}, parameters: ${allParameters.length} (${secretCount} secret)`)
console.log(`written to ${OUTPUT}`)
if (empty.length) {
  console.log(`providers without parameters (${empty.length}): ${empty.map((p) => p.code).join(', ')}`)
}
