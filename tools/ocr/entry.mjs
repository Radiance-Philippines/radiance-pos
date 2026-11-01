// The DR reader (#144; owner, 2026-10-28: "scanning it will run a ocr model from china most leightweight. with
// limitation.", dialog: in the browser, pre-fill + DR photos only). PaddleOCR's PP-OCRv6 tiny (Baidu, the lightest
// of its models: ~1.9 MB detection + ~4.5 MB recognition) through ppu-paddle-ocr (MIT) on onnxruntime-web's
// WebAssembly build, one thread (no cross-origin isolation needed), on the owner's own phone or PC: the photo never
// leaves the device. tools/ocr/build.sh bundles this into public/js/lib/ocr/rpos-ocr.min.js; the models and the
// runtime are served once for every shop from the site's /rpos-ocr/<version>/ (tools/ocr/README.md).
//   window.RposOcr.read(canvas, base) -> { text, lines: [string], boxes: [[{ text, box: { x, y, width, height } }]], confidence }
//   boxes: each line's words with where they sit on the canvas (#196: Upload DR puts a slanted DR row back together)
import * as ort from 'onnxruntime-web';
import { PaddleOcrService } from 'ppu-paddle-ocr/web';

let service = null;

async function open(base) {
    if (service !== null) {
        return service;
    }
    ort.env.wasm.wasmPaths = base;
    ort.env.wasm.numThreads = 1;
    const next = new PaddleOcrService({
        model: {
            detection: base + 'PP-OCRv6_tiny_det.ort',
            recognition: base + 'PP-OCRv6_tiny_rec.ort',
            charactersDictionary: base + 'ppocrv6_tiny_dict.txt',
        },
        // each detected box read on its own: a DR's few dozen boxes, the most exact (a line's boxes merged lost the
        // "1" of "1,228.00" in testing)
        recognition: { strategy: 'per-box' },
        session: { executionProviders: ['wasm'] },
    });
    await next.initialize();
    service = next;

    return service;
}

async function read(canvas, base) {
    const ocr = await open(base);
    const result = await ocr.recognize(canvas);
    const lines = (result.lines || []).map((line) => line.map((item) => item.text).join(' ').trim()).filter((line) => line !== '');
    const boxes = (result.lines || []).map((line) => line.map((item) => ({ text: item.text, box: item.box })));

    return { text: result.text || lines.join('\n'), lines, boxes, confidence: result.confidence || 0 };
}

window.RposOcr = { read };
