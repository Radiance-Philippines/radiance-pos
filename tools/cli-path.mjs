// A file or folder given on a tool's command line, made absolute and kept where the tool may read and write: this
// checkout's folder of repositories (radiance-pos-apps' p310.json sits beside it), the folder the tool runs in, or the
// temp folder. A slip in an argument ("../../..", a NUL, an empty value) stops the tool instead of touching another file.
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const workspace = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');

/** The argument as an absolute path inside the allowed folders; throws otherwise */
export function cliPath(arg, what = 'path') {
    if (typeof arg !== 'string' || arg === '' || arg.includes('\0')) {
        throw new Error(`${what}: a path is needed`);
    }
    const resolved = path.resolve(arg);
    const allowed = [workspace, process.cwd(), os.tmpdir()].map((dir) => path.resolve(dir));
    if (!allowed.some((dir) => resolved === dir || resolved.startsWith(dir + path.sep))) {
        throw new Error(`${what}: ${resolved} is outside ${allowed.join(', ')}`);
    }
    return resolved;
}
