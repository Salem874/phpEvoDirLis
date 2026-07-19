<?php

declare(strict_types=1);

/**
 * EvdirIconRegistry — the extension → icon-category whitelist and the
 * per-extension icon slug + colour registry (docs/plans/03-design.md §4,
 * issue #16).
 *
 * ICON MODEL (revised, issue #16 — SUPERSEDES the monochrome-mask decision of
 * design §4.1 for COLOUR only; the accessibility rules §3.7/§3.8 and the CSP
 * note still hold): every file type renders as a full-colour, self-labelled
 * "file badge" — a `<span class="ficon ficon-<slug>" aria-hidden="true">` whose
 * `background-image` is a base64 SVG data-URI. There are TWO variants per slug
 * (light + dark theme); the icon CSS swaps them by `prefers-color-scheme` and
 * the explicit `data-theme` toggle (design §2.1/§2.3). `background-image:
 * url(data:…)` is governed by `img-src 'self' data:` (allowed) so the colour
 * data-URIs stay CSP-compliant; there is still no inline SVG in the DOM.
 *
 * This class is the single source of truth for:
 *  - the *extension → category slug* mapping (category()), used for the
 *    accessible Type-column label and for the badge's category COLOUR;
 *  - the *extension → icon slug* mapping (iconSlug()), used for the
 *    `.ficon-<slug>` class — one distinct icon per extension;
 *  - the human, screen-reader *type label* per category (label(), §3.8);
 *  - the per-category light/dark band COLOUR pair (colors()).
 * It holds NO SVG bytes: build.php composes the badge SVGs from the label
 * (= the extension) + the category colour and emits their base64 data-URIs
 * into 07-icons.css. Keeping category()/iconSlug() as whitelists is also what
 * closes the "raw extension into a class attribute" XSS (docs/plans/
 * 02-security.md V13): the template only ever prints a slug returned here.
 *
 * Tie-breaks (documented in §4.3):
 *  - `.ts`   → web       (TypeScript is far more common here than MPEG-TS)
 *  - `.key`  → key       (PEM key material, not Keynote — the safer default)
 *  - `.wasm` → web       (a web technology in this tool's context)
 *  - `.bin`  → disk-image (bin/cue disc images; ambiguous with raw binaries)
 * Extensionless / dotfile basenames (dockerfile, makefile, .gitignore, .env,
 * .editorconfig, license, readme) are matched on the full lowercased basename
 * before the extension table.
 *
 * Directories are assigned 'folder' by the caller (the listing), never here.
 */
final class EvdirIconRegistry
{
    /**
     * The 30 category slugs, in the design §4.2 order. Each category has a
     * human label (label()) and a light/dark band colour pair (colors()).
     *
     * @return list<string>
     */
    public static function categories(): array
    {
        return [
            'folder', 'image', 'image-vector', 'image-raw', 'video', 'audio',
            'archive', 'code', 'web', 'data', 'config', 'spreadsheet',
            'document', 'pdf', 'presentation', 'text', 'markup-doc', 'notebook',
            'ebook', 'font', 'design', '3d', 'cad', 'database', 'disk-image',
            'certificate', 'key', 'executable', 'package', 'generic',
        ];
    }

    /**
     * Map a file extension (or a full dotfile/extensionless basename) to one of
     * the 30 category slugs. Unknown or null input → 'generic'. Case-insensitive.
     *
     * @param string|null $extension e.g. 'pdf', 'JPG', '.gitignore', 'dockerfile'.
     */
    public static function category(?string $extension): string
    {
        if ($extension === null) {
            return 'generic';
        }

        $key = strtolower(trim($extension));
        if ($key === '') {
            return 'generic';
        }

        // 1. Full-basename matches (dotfiles / extensionless) take priority so
        //    e.g. '.gitignore' and 'makefile' resolve before the ext table.
        $basenames = self::basenameMap();
        if (isset($basenames[$key])) {
            return $basenames[$key];
        }

        // 2. Strip a single leading dot so other dotfiles (e.g. '.gitattributes')
        //    fall through to their extension entry.
        $key = ltrim($key, '.');
        if ($key === '') {
            return 'generic';
        }

        // 3. Extension table (the bulk of §4.3).
        return self::extensionMap()[$key] ?? 'generic';
    }

    /**
     * Map a file extension (or dotfile/extensionless basename) to the CSS-safe
     * icon slug used in the `.ficon-<slug>` class. One distinct icon per
     * extension. The slug keeps only [a-z0-9]; unknown/empty → 'generic'.
     *
     * Because the class is always prefixed `ficon-`, digit-leading extensions
     * ('7z', '3ds') are fine — the class itself starts with 'f'. The returned
     * slug is guaranteed to be a member of iconSlugs(), i.e. an icon exists for
     * it; anything without an icon degrades to 'generic'.
     *
     * @param string|null $extension e.g. 'pdf', 'JPG', '7z', '.gitignore'.
     */
    public static function iconSlug(?string $extension): string
    {
        if ($extension === null) {
            return 'generic';
        }

        $key = strtolower(trim($extension));
        if ($key === '') {
            return 'generic';
        }

        // Strip a single leading dot, then keep only CSS-class-safe chars.
        $slug = preg_replace('/[^a-z0-9]/', '', ltrim($key, '.')) ?? '';
        if ($slug === '') {
            return 'generic';
        }

        /** @var array<string, true>|null $set */
        static $set = null;
        if ($set === null) {
            $set = array_fill_keys(self::iconSlugs(), true);
        }

        return isset($set[$slug]) ? $slug : 'generic';
    }

    /**
     * The full, sorted list of icon slugs that have a generated icon: every
     * mapped extension (sanitised to [a-z0-9]) plus 'folder' and 'generic'.
     * build.php generates a light + dark SVG for each of these and the build
     * integrity check asserts both variants exist.
     *
     * @return list<string>
     */
    public static function iconSlugs(): array
    {
        /** @var list<string>|null $slugs */
        static $slugs = null;
        if ($slugs !== null) {
            return $slugs;
        }

        $set = ['folder' => true, 'generic' => true];
        foreach (array_keys(self::extensionMap()) as $ext) {
            $slug = preg_replace('/[^a-z0-9]/', '', (string) $ext) ?? '';
            if ($slug !== '') {
                $set[$slug] = true;
            }
        }

        $out = array_keys($set);
        sort($out);

        return $slugs = $out;
    }

    /**
     * A human, screen-reader-friendly type label for a category slug. Feeds the
     * accessible Type column (design §3.7/§3.8) so file type is conveyed
     * non-visually — this stays CATEGORY-level (e.g. "Spreadsheet") even though
     * the visual badge now shows the extension. Any unrecognised slug degrades
     * to the generic 'File'.
     */
    public static function label(string $category): string
    {
        return match ($category) {
            'folder'       => 'Folder',
            'image'        => 'Image',
            'image-vector' => 'Vector image',
            'image-raw'    => 'Raw image',
            'video'        => 'Video',
            'audio'        => 'Audio',
            'archive'      => 'Archive',
            'code'         => 'Source code',
            'web'          => 'Web document',
            'data'         => 'Data file',
            'config'       => 'Configuration file',
            'spreadsheet'  => 'Spreadsheet',
            'document'     => 'Document',
            'pdf'          => 'PDF document',
            'presentation' => 'Presentation',
            'text'         => 'Text file',
            'markup-doc'   => 'Markup document',
            'notebook'     => 'Notebook',
            'ebook'        => 'E-book',
            'font'         => 'Font',
            'design'       => 'Design file',
            '3d'           => '3D model',
            'cad'          => 'CAD drawing',
            'database'     => 'Database',
            'disk-image'   => 'Disk image',
            'certificate'  => 'Certificate',
            'key'          => 'Key file',
            'executable'   => 'Executable',
            'package'      => 'Package',
            default        => 'File',
        };
    }

    /**
     * Per-category band COLOUR pairs, [light, dark], for the file badge (the
     * solid band across the lower third of the page). The light value paints
     * the band on the near-white light-theme page; the dark value is a
     * brightened variant that reads on the dark-theme page. build.php picks a
     * contrasting label-text colour (white or near-black) per band at generate
     * time, so both variants keep legible labels. Folder uses the app accent
     * (design §2.2). Palette (light / dark):
     *
     *   folder        blue    #2563eb / #60a5fa   (app accent)
     *   image         green   #1f9d55 / #48c78e
     *   image-vector  teal    #0d9488 / #2dd4bf
     *   image-raw     green   #15803d / #4ade80
     *   video         purple  #7c3aed / #a78bfa
     *   audio         cyan    #0e7490 / #22d3ee
     *   archive       amber   #b45309 / #f59e0b
     *   code          blue    #1d4ed8 / #5aa0ff
     *   web           indigo  #4338ca / #818cf8
     *   data          indigo  #4f46e5 / #a5b4fc
     *   config        slate   #475569 / #94a3b8
     *   spreadsheet   emerald #059669 / #34d399
     *   document      red     #c62828 / #ff6b6b
     *   pdf           red     #b91c1c / #f87171
     *   presentation  orange  #ea580c / #fb923c
     *   text          gray    #64748b / #cbd5e1
     *   markup-doc    cyan    #0891b2 / #67e8f9
     *   notebook      violet  #6d28d9 / #c4b5fd
     *   ebook         gold    #a16207 / #fbbf24
     *   font          pink    #be185d / #f472b6
     *   design        magenta #db2777 / #f9a8d4
     *   3d            violet  #7c3aed / #c4b5fd
     *   cad           sky     #0369a1 / #38bdf8
     *   database      teal    #155e75 / #2dd4bf
     *   disk-image    rust    #9a3412 / #fdba74
     *   certificate   gold    #a16207 / #fcd34d
     *   key           yellow  #ca8a04 / #facc15
     *   executable    red     #dc2626 / #f87171
     *   package       orange  #d97706 / #fbbf24
     *   generic       gray    #64748b / #94a3b8
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function colors(): array
    {
        return [
            'folder'       => ['#2563eb', '#60a5fa'],
            'image'        => ['#1f9d55', '#48c78e'],
            'image-vector' => ['#0d9488', '#2dd4bf'],
            'image-raw'    => ['#15803d', '#4ade80'],
            'video'        => ['#7c3aed', '#a78bfa'],
            'audio'        => ['#0e7490', '#22d3ee'],
            'archive'      => ['#b45309', '#f59e0b'],
            'code'         => ['#1d4ed8', '#5aa0ff'],
            'web'          => ['#4338ca', '#818cf8'],
            'data'         => ['#4f46e5', '#a5b4fc'],
            'config'       => ['#475569', '#94a3b8'],
            'spreadsheet'  => ['#059669', '#34d399'],
            'document'     => ['#c62828', '#ff6b6b'],
            'pdf'          => ['#b91c1c', '#f87171'],
            'presentation' => ['#ea580c', '#fb923c'],
            'text'         => ['#64748b', '#cbd5e1'],
            'markup-doc'   => ['#0891b2', '#67e8f9'],
            'notebook'     => ['#6d28d9', '#c4b5fd'],
            'ebook'        => ['#a16207', '#fbbf24'],
            'font'         => ['#be185d', '#f472b6'],
            'design'       => ['#db2777', '#f9a8d4'],
            '3d'           => ['#7c3aed', '#c4b5fd'],
            'cad'          => ['#0369a1', '#38bdf8'],
            'database'     => ['#155e75', '#2dd4bf'],
            'disk-image'   => ['#9a3412', '#fdba74'],
            'certificate'  => ['#a16207', '#fcd34d'],
            'key'          => ['#ca8a04', '#facc15'],
            'executable'   => ['#dc2626', '#f87171'],
            'package'      => ['#d97706', '#fbbf24'],
            'generic'      => ['#64748b', '#94a3b8'],
        ];
    }

    /**
     * Full lowercased-basename → category overrides (checked before the
     * extension table). See the class docblock for the documented set.
     *
     * @return array<string, string>
     */
    private static function basenameMap(): array
    {
        return [
            'dockerfile'    => 'config',
            'containerfile' => 'config',
            'makefile'      => 'config',
            'gnumakefile'   => 'config',
            'cmakelists.txt' => 'config',
            'procfile'      => 'config',
            'vagrantfile'   => 'config',
            'jenkinsfile'   => 'config',
            'brewfile'      => 'config',
            'gemfile'       => 'config',
            'rakefile'      => 'config',
            'justfile'      => 'config',
            '.gitignore'    => 'config',
            '.gitattributes' => 'config',
            '.gitmodules'   => 'config',
            '.env'          => 'config',
            '.editorconfig' => 'config',
            '.dockerignore' => 'config',
            '.npmrc'        => 'config',
            '.babelrc'      => 'config',
            '.eslintrc'     => 'config',
            '.prettierrc'   => 'config',
            '.htaccess'     => 'config',
            'license'       => 'document',
            'licence'       => 'document',
            'copying'       => 'document',
            'authors'       => 'document',
            'notice'        => 'document',
            'readme'        => 'markup-doc',
            'changelog'     => 'markup-doc',
            'contributing'  => 'markup-doc',
        ];
    }

    /**
     * The full extension → category table (design §4.3, expanded for issue #16
     * to comprehensive coverage — ~400 extensions across the 30 categories),
     * flattened from the per-category source lists. Built once and memoised.
     * Ambiguous extensions (ts, key, wasm, bin) are resolved by the explicit
     * overrides at the end. No extension appears in two groups (asserted by the
     * test suite so the last-writer-wins flatten never silently mis-categorises).
     *
     * @return array<string, string>
     */
    private static function extensionMap(): array
    {
        /** @var array<string, string>|null $flat */
        static $flat = null;
        if ($flat !== null) {
            return $flat;
        }

        $groups = [
            'image' => [
                'jpg', 'jpeg', 'jpe', 'jfif', 'jif', 'pjpeg', 'pjp', 'png',
                'apng', 'gif', 'bmp', 'dib', 'tiff', 'tif', 'webp', 'avif',
                'heic', 'heif', 'heics', 'heifs', 'jxl', 'ico', 'cur', 'tga',
                'targa', 'pcx', 'xpm', 'xbm', 'pbm', 'pgm', 'ppm', 'pnm',
                'wbmp', 'jp2', 'j2k', 'jpf', 'jpx', 'jpm', 'mj2', 'pict', 'pct',
                'hdr', 'exr', 'qoi', 'dds',
            ],
            'image-vector' => [
                'svg', 'svgz', 'eps', 'epsf', 'epsi', 'ps', 'emf', 'wmf',
                'cgm', 'cdr', 'sk', 'sk1',
            ],
            'image-raw' => [
                'raw', 'cr2', 'cr3', 'crw', 'nef', 'nrw', 'arw', 'srf', 'sr2',
                'dng', 'orf', 'rw2', 'raf', 'pef', 'ptx', 'x3f', 'mrw', 'mef',
                'mos', 'iiq', '3fr', 'fff', 'dcr', 'kdc', 'erf', 'rwl', 'srw',
            ],
            'video' => [
                'mp4', 'm4v', 'mkv', 'webm', 'mov', 'qt', 'avi', 'wmv', 'flv',
                'f4v', 'mpg', 'mpeg', 'mpe', 'm2v', 'm2ts', 'mts', 'ogv', '3gp',
                '3g2', 'vob', 'divx', 'xvid', 'rm', 'rmvb', 'asf', 'mxf', 'dv',
                'mng', 'y4m', 'swf', 'av1', 'hevc', 'h264', 'h265',
            ],
            'audio' => [
                'mp3', 'wav', 'flac', 'aac', 'ogg', 'oga', 'opus', 'm4a', 'm4b',
                'wma', 'aiff', 'aif', 'aifc', 'alac', 'mid', 'midi', 'amr',
                'ape', 'ac3', 'dts', 'wv', 'mka', 'spx', 'caf', 'au', 'snd',
                'ra', 'gsm', 'dsf', 'dff', 'mp2', 'mpa', 'aax', 'it', 'xm',
                'mod', 's3m',
            ],
            'archive' => [
                'zip', 'zipx', 'tar', 'gz', 'tgz', 'bz2', 'tbz', 'tbz2', '7z',
                'rar', 'xz', 'txz', 'zst', 'zstd', 'br', 'lz4', 'lz', 'lzma',
                'lzo', 'cab', 'arj', 'z', 'taz', 'cpio', 'pax', 'ace', 'lha',
                'lzh', 'sit', 'sitx', 'zpaq', 'wim',
            ],
            'package' => [
                'deb', 'rpm', 'apk', 'aab', 'appimage', 'snap', 'flatpak',
                'pkg', 'mpkg', 'dmg', 'msi', 'msix', 'msp', 'appx', 'nupkg',
                'whl', 'egg', 'jar', 'war', 'ear', 'gem', 'crate', 'vsix',
                'xpi', 'crx',
            ],
            'code' => [
                'c', 'h', 'i', 'cpp', 'cc', 'cxx', 'hpp', 'hh', 'hxx', 'tcc',
                'cs', 'csx', 'java', 'kt', 'kts', 'scala', 'sc', 'clj', 'cljs',
                'cljc', 'edn', 'ex', 'exs', 'eex', 'leex', 'erl', 'hrl', 'go',
                'rs', 'rlib', 'rb', 'rbw', 'rake', 'gemspec', 'py', 'pyi',
                'pyc', 'pyw', 'pyx', 'pxd', 'php', 'php3', 'php4', 'php5',
                'php7', 'phps', 'phtml', 'pht', 'pl', 'pm', 'pod', 'lua', 'r',
                'jl', 'dart', 'swift', 'zig', 'nim', 'nims', 'hs', 'lhs', 'ml',
                'mli', 'mll', 'mly', 'fs', 'fsi', 'fsx', 'vb', 'vbs', 'vba',
                'bas', 'asm', 's', 'nasm', 'd', 'di', 'cr', 'v', 'sv', 'svh',
                'sol', 'move', 'rkt', 'scm', 'ss', 'lisp', 'lsp', 'el', 'awk',
                'pas', 'pp', 'dpr', 'groovy', 'gvy', 'gradle', 'sh', 'bash',
                'zsh', 'fish', 'ksh', 'csh', 'tcsh', 'ps1', 'psm1', 'psd1',
                'bat', 'cmd', 'mm',
            ],
            'web' => [
                'html', 'htm', 'xhtml', 'shtml', 'xht', 'css', 'scss', 'sass',
                'less', 'styl', 'pcss', 'postcss', 'js', 'mjs', 'cjs', 'jsx',
                'ts', 'tsx', 'vue', 'svelte', 'astro', 'wasm', 'coffee', 'elm',
                'hbs', 'handlebars', 'mustache', 'ejs', 'pug', 'jade', 'njk',
                'twig', 'liquid', 'marko', 'haml', 'slim', 'erb', 'jsp', 'asp',
                'aspx', 'cshtml', 'webmanifest',
            ],
            'data' => [
                'json', 'jsonc', 'json5', 'jsonl', 'ndjson', 'geojson',
                'topojson', 'jsonld', 'xml', 'xsd', 'xsl', 'xslt', 'rss',
                'atom', 'yaml', 'yml', 'toml', 'csv', 'tsv', 'psv', 'parquet',
                'avro', 'arrow', 'orc', 'feather', 'proto', 'graphql', 'gql',
                'hdf5', 'h5', 'nc', 'cdf', 'mat', 'npy', 'npz', 'pkl', 'sav',
                'dta', 'rds', 'bson', 'cbor', 'msgpack', 'har', 'ldif',
            ],
            'config' => [
                'ini', 'cfg', 'conf', 'config', 'env', 'dotenv', 'properties',
                'props', 'editorconfig', 'gitignore', 'gitattributes',
                'gitmodules', 'dockerignore', 'npmrc', 'yarnrc', 'nvmrc',
                'babelrc', 'eslintrc', 'prettierrc', 'stylelintrc',
                'browserslistrc', 'lock', 'dockerfile', 'containerfile', 'tf',
                'tfvars', 'tfstate', 'hcl', 'nix', 'nomad', 'service',
                'desktop', 'reg', 'inf', 'htaccess', 'htpasswd',
            ],
            'spreadsheet' => [
                'xls', 'xlsx', 'xlsm', 'xlsb', 'xlt', 'xltx', 'xltm', 'xlw',
                'ods', 'ots', 'fods', 'numbers', 'gsheet', 'dif', 'sylk', 'slk',
            ],
            'document' => [
                'doc', 'docx', 'docm', 'dot', 'dotx', 'dotm', 'odt', 'ott',
                'fodt', 'rtf', 'pages', 'wpd', 'wps', 'abw', 'sxw', 'hwp',
                'lwp', 'uot', 'gdoc',
            ],
            'pdf' => ['pdf', 'xps', 'oxps'],
            'presentation' => [
                'ppt', 'pptx', 'pptm', 'pps', 'ppsx', 'ppsm', 'pot', 'potx',
                'potm', 'odp', 'otp', 'fodp', 'gslides', 'sxi',
            ],
            'text' => [
                'txt', 'log', 'text', 'me', 'nfo', 'diff', 'patch', 'srt',
                'sub', 'vtt', 'ass', 'ssa', 'sbv', 'list', 'err',
            ],
            'markup-doc' => [
                'md', 'mdx', 'markdown', 'mkd', 'mdown', 'mdwn', 'mdtext',
                'rst', 'rest', 'adoc', 'asciidoc', 'org', 'tex', 'texi',
                'latex', 'ltx', 'sty', 'bib', 'creole', 'textile', 'wiki',
                'pod6', 'rdoc', 'roff', 'troff',
            ],
            'notebook' => ['ipynb', 'rmd', 'rmarkdown', 'qmd', 'nb'],
            'ebook' => [
                'epub', 'mobi', 'azw', 'azw3', 'azw4', 'kfx', 'fb2', 'fbz',
                'djvu', 'djv', 'cbz', 'cbr', 'cb7', 'cbt', 'lit', 'prc', 'lrf',
                'opf',
            ],
            'font' => [
                'woff', 'woff2', 'ttf', 'ttc', 'otf', 'otc', 'eot', 'pfb',
                'pfa', 'pfm', 'afm', 'fon', 'fnt', 'bdf', 'pcf', 'sfd', 'dfont',
                'ufo',
            ],
            'design' => [
                'fig', 'sketch', 'xd', 'ai', 'psd', 'psb', 'pdd', 'indd',
                'idml', 'indt', 'afdesign', 'afphoto', 'afpub', 'xcf', 'clip',
                'procreate', 'kra', 'ora', 'graffle', 'drawio', 'dia', 'vsdx',
                'vsd', 'ase', 'aco', 'swatches',
            ],
            '3d' => [
                'blend', 'blend1', 'obj', 'mtl', 'stl', 'gltf', 'glb', 'fbx',
                'dae', '3ds', 'max', 'c4d', 'ma', 'mb', 'ply', 'usd', 'usda',
                'usdc', 'usdz', '3mf', 'abc', 'x3d', 'wrl', 'vrml', 'lwo',
                'lws', 'lxo', 'off',
            ],
            'cad' => [
                'dwg', 'dxf', 'dwf', 'dwt', 'step', 'stp', 'stpz', 'iges',
                'igs', 'sldprt', 'sldasm', 'slddrw', 'ipt', 'iam', 'idw',
                'catpart', 'catproduct', 'f3d', 'f3z', 'skp', 'rvt', 'rfa',
                'dgn', '3dm', 'scad',
            ],
            'database' => [
                'db', 'db3', 'sqlite', 'sqlite3', 'sqlitedb', 's3db', 'mdb',
                'accdb', 'mde', 'accde', 'sql', 'ddl', 'dump', 'bak', 'myd',
                'myi', 'frm', 'ndf', 'ldf', 'mdf', 'dbf', 'pdb', 'realm',
            ],
            'disk-image' => [
                'iso', 'img', 'udf', 'vhd', 'vhdx', 'vmdk', 'vdi', 'qcow',
                'qcow2', 'hdd', 'ova', 'ovf', 'cue', 'nrg', 'toast', 'dsk',
                'fdi', 'daa',
            ],
            'certificate' => [
                'pem', 'crt', 'cer', 'der', 'p7b', 'p7c', 'p7s', 'csr', 'cert',
            ],
            'key' => [
                'pfx', 'p12', 'pkcs12', 'gpg', 'pgp', 'asc', 'kdbx', 'keystore',
                'jks', 'ppk', 'keychain',
            ],
            'executable' => [
                'exe', 'dll', 'so', 'dylib', 'com', 'run', 'out', 'o', 'a',
                'lib', 'elf', 'app', 'ko', 'sys', 'msc', 'gadget',
            ],
        ];

        $out = [];
        foreach ($groups as $category => $exts) {
            foreach ($exts as $ext) {
                $out[$ext] = $category;
            }
        }

        // Explicit tie-break overrides (applied last so they always win).
        $out['ts'] = 'web';    // TypeScript, not MPEG-TS video
        $out['key'] = 'key';   // PEM key material, not Keynote
        $out['wasm'] = 'web';  // WebAssembly as a web asset
        $out['bin'] = 'disk-image'; // bin/cue disc image

        return $flat = $out;
    }
}
