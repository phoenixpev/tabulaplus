import fs from 'node:fs'
import path from 'node:path'

const VIRTUAL_ENV_ID = 'virtual:tabula-env'
const RESOLVED_VIRTUAL_ENV_ID = `\0${VIRTUAL_ENV_ID}`
const COMPONENTS_PREFIX = '@tabula/components/'

/**
 * Resolve the Composer vendor directory relative to the Vite project root.
 *
 * @param {string} root
 * @param {string | undefined} explicitVendorDir
 * @returns {string}
 */
function resolveVendorDir(root, explicitVendorDir) {
    if (typeof explicitVendorDir === 'string' && explicitVendorDir.trim() !== '') {
        return path.resolve(root, explicitVendorDir.trim())
    }

    const composerPath = path.join(root, 'composer.json')
    if (fs.existsSync(composerPath)) {
        try {
            const raw = fs.readFileSync(composerPath, 'utf8')
            const parsed = JSON.parse(raw)
            const configured = parsed?.config?.['vendor-dir']
            if (typeof configured === 'string' && configured.trim() !== '') {
                return path.resolve(root, configured.trim())
            }
        } catch {
            // Fall back to default 'vendor' when composer.json cannot be parsed.
        }
    }

    return path.resolve(root, 'vendor')
}

/**
 * Walk upward from the project root to detect an installed npm package.
 *
 * @param {string} startDir
 * @param {string} packageName
 * @returns {boolean}
 */
function hasInstalledPackage(startDir, packageName) {
    let current = path.resolve(startDir)

    while (true) {
        const candidate = path.join(current, 'node_modules', ...packageName.split('/'), 'package.json')
        if (fs.existsSync(candidate)) {
            return true
        }

        const parent = path.dirname(current)
        if (parent === current) {
            return false
        }
        current = parent
    }
}

/**
 * Resolve an optional relative file path inside a base directory, checking common extensions.
 *
 * @param {string} baseDir
 * @param {string} subPath
 * @returns {string | null}
 */
function findExistingComponentFile(baseDir, subPath) {
    const cleanSubPath = subPath.replace(/^\/+/, '')
    const candidates = [
        path.join(baseDir, cleanSubPath),
        path.join(baseDir, `${cleanSubPath}.vue`),
        path.join(baseDir, `${cleanSubPath}.ts`),
    ]

    for (const candidate of candidates) {
        if (fs.existsSync(candidate) && fs.statSync(candidate).isFile()) {
            return candidate
        }
    }

    return null
}

/**
 * Vite plugin for Composer-distributed resurgencebird/tabulaplus frontend source.
 *
 * @param {import('./vite-plugin.d.mts').TabulaVitePluginOptions} [options]
 * @returns {import('vite').Plugin}
 */
export default function tabula(options = {}) {
    let root = process.cwd()
    let packageResourcesDir = ''
    let packageJsDir = ''
    let packageComponentsDir = ''
    let ejectedComponentsDir = ''
    let hasTanStackQuery = false

    function initializePaths(projectRoot) {
        root = path.resolve(projectRoot)
        const vendorDir = resolveVendorDir(root, options.vendorDir)
        packageResourcesDir = path.resolve(vendorDir, 'resurgencebird', 'tabulaplus', 'resources')
        packageJsDir = path.join(packageResourcesDir, 'js')
        packageComponentsDir = path.join(packageJsDir, 'components')
        ejectedComponentsDir = path.resolve(
            root,
            typeof options.ejectedDir === 'string' && options.ejectedDir.trim() !== ''
                ? options.ejectedDir.trim()
                : path.join('resources', 'js', 'vendor', 'tabula', 'components'),
        )
        hasTanStackQuery =
            typeof options.hasTanStackQuery === 'boolean'
                ? options.hasTanStackQuery
                : hasInstalledPackage(root, '@tanstack/vue-query')
    }

    initializePaths(root)

    return {
        name: 'tabula',
        enforce: 'pre',

        config(userConfig) {
            initializePaths(userConfig?.root ?? process.cwd())

            return {
                resolve: {
                    alias: [
                        {
                            find: /^@tabula$/,
                            replacement: path.join(packageJsDir, 'index.ts'),
                        },
                        {
                            find: '@tabula/headless',
                            replacement: path.join(packageJsDir, 'headless.ts'),
                        },
                        {
                            find: '@tabula/testing',
                            replacement: path.join(packageJsDir, 'testing.ts'),
                        },
                        {
                            find: '@tabula/transports/fetch',
                            replacement: path.join(packageJsDir, 'transports', 'fetchTransport.ts'),
                        },
                        {
                            find: '@tabula/transports/tanstack-query',
                            replacement: path.join(packageJsDir, 'transports', 'tanstackQueryTransport.ts'),
                        },
                        {
                            find: '@tabula/transports/inertia',
                            replacement: path.join(packageJsDir, 'transports', 'inertiaTransport.ts'),
                        },
                        {
                            find: '@tabula/components',
                            replacement: packageComponentsDir,
                        },
                        {
                            find: '@tabula',
                            replacement: packageJsDir,
                        },
                    ],
                },
                server: {
                    fs: {
                        allow: [packageResourcesDir],
                    },
                },
            }
        },

        configResolved(resolvedConfig) {
            initializePaths(resolvedConfig.root)
        },

        resolveId(source) {
            if (source === VIRTUAL_ENV_ID) {
                return RESOLVED_VIRTUAL_ENV_ID
            }

            if (source.startsWith(COMPONENTS_PREFIX)) {
                const subPath = source.slice(COMPONENTS_PREFIX.length)
                const ejectedFile = findExistingComponentFile(ejectedComponentsDir, subPath)
                if (ejectedFile !== null) {
                    return ejectedFile
                }

                const packageFile = findExistingComponentFile(packageComponentsDir, subPath)
                return packageFile ?? path.join(packageComponentsDir, subPath)
            }

            // Vite's built-in alias plugin expands `@tabula/components/*` before user `pre` plugins,
            // so also check for ejected overrides when `resolveId` receives the expanded vendor path.
            const componentsDirPrefix = packageComponentsDir.endsWith(path.sep)
                ? packageComponentsDir
                : `${packageComponentsDir}${path.sep}`
            if (source.startsWith(componentsDirPrefix) && !source.includes('?')) {
                const subPath = source.slice(componentsDirPrefix.length)
                return findExistingComponentFile(ejectedComponentsDir, subPath)
            }

            return null
        },

        load(id) {
            if (id !== RESOLVED_VIRTUAL_ENV_ID) {
                return null
            }

            if (hasTanStackQuery) {
                return [
                    'export const hasTanStackQuery = true;',
                    "export { createTanStackQueryTransport } from '@tabula/transports/tanstack-query';",
                    '',
                ].join('\n')
            }

            return [
                'export const hasTanStackQuery = false;',
                'export const createTanStackQueryTransport = undefined;',
                '',
            ].join('\n')
        },
    }
}
