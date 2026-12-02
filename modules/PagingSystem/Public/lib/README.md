# Third party files of the page editor

The page editor loads these files from the site, so editing works with no network access beyond the site itself. They are the versions the editor was tried with, copied as they were published, and not edited.

| Folder | Package | Version | Licence |
| :-- | :-- | :-- | :-- |
| `grapesjs` | grapesjs | 0.22.5 | BSD-3-Clause |
| `plugins` | grapesjs-parser-postcss | 1.0.3 | BSD-3-Clause |
| `plugins` | grapesjs-custom-code | 1.0.2 | BSD-3-Clause |
| `plugins` | grapesjs-tui-image-editor | 1.0.2 | BSD-3-Clause |
| `plugins` | grapesjs-style-gradient | 3.0.3 | BSD-3-Clause |
| `plugins` | grapesjs-style-bg | 2.0.2 | MIT |
| `plugins` | grapesjs-style-filter | 1.0.2 | BSD-3-Clause |
| `grapick` | grapick | 0.1.13 | MIT |
| `font-awesome` | font-awesome, the stylesheet and the woff2, woff and ttf fonts | 4.7.0 | OFL-1.1 for the fonts, MIT for the stylesheet |
| `tui` | tui-code-snippet | 1.5.2 | MIT |
| `tui` | tui-color-picker | 2.2.7 | MIT |
| `tui` | tui-image-editor | 3.15.2 | MIT |

The GrapesJS files and the plugins match the SRI hashes the editor page used when it loaded them from a CDN. The `tui` files and the fonts match the copies of the same version on npm. The image editor plugin is told to load the `tui` files from here, because its default is to fetch them from `uicdn.toast.com` when the editor opens.

To change a version, replace the file and the matching row, and check the new file against the hash that npm or the project publishes.
