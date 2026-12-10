// A file or folder given on a tool's command line, made absolute and kept where the tool may read and write: this
// checkout's folder of repositories (radiance-pos-apps' p310.json sits beside it) or the temp folder. A slip in an
// argument ("../../..", a NUL, an empty value) stops the tool instead of touching another file.
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const WORKSPACE = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const TEMP = path.resolve(os.tmpdir());

/** The argument as an absolute path inside the workspace or the temp folder; throws otherwise */
export function cliPath(arg, what = 'path') {
    if (typeof arg !== 'string' || arg === '' || arg.includes('\0')) {
        throw new Error(`${what}: a path is needed`);
    }
    const resolved = path.resolve(arg);
    if (resolved.startsWith(WORKSPACE + path.sep)) {
        return resolved;
    }
    if (resolved.startsWith(TEMP + path.sep)) {
        return resolved;
    }
    throw new Error(`${what}: ${resolved} is outside ${WORKSPACE} and ${TEMP}`);
}
