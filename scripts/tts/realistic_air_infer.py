"""French synthesis with the local Realistic-Air 0.6B model.

Called by App\\Services\\RealisticAirClient through the model's own virtualenv.
Loads the checkpoint from disk (no network), clones the reference voice and
writes a 44.1 kHz WAV.

The model is autoregressive zero-shot: a whole narration in one pass drifts
and ends up as a sub-second clip. The caller therefore sends one sentence
group per line; each group is generated separately and the results are
concatenated with a short silence, loading the model only once.
"""

import argparse
import sys
from pathlib import Path

import numpy as np
import soundfile as sf
import torch
from transformers import AutoModel, AutoProcessor

SILENCE_SECONDS = 0.18


def read_lines(value: str) -> list[str]:
    text = Path(value).read_text(encoding="utf-8-sig")
    return [line.strip() for line in text.splitlines() if line.strip()]


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--model", required=True)
    parser.add_argument("--text-file", required=True)
    parser.add_argument("--ref-audio", required=True)
    parser.add_argument("--ref-text-file", required=True)
    parser.add_argument("--out", required=True)
    parser.add_argument("--threads", type=int, default=4)
    parser.add_argument("--temperature", type=float, default=0.7)
    parser.add_argument("--top-p", type=float, default=0.95)
    parser.add_argument("--max-new-tokens", type=int, default=4096)
    args = parser.parse_args()

    ref_text = Path(args.ref_text_file).read_text(encoding="utf-8-sig").strip()
    chunks = read_lines(args.text_file)

    if not chunks:
        print("empty narration text", file=sys.stderr)
        return 2

    torch.set_num_threads(max(1, args.threads))

    processor = AutoProcessor.from_pretrained(
        args.model, trust_remote_code=True, local_files_only=True
    )
    model = (
        AutoModel.from_pretrained(
            args.model,
            trust_remote_code=True,
            dtype=torch.float32,
            local_files_only=True,
        )
        .eval()
        .to("cpu")
    )
    sample_rate = model.config.codec_sample_rate

    pieces = []
    for index, chunk in enumerate(chunks):
        inputs = processor(
            text=[chunk],
            reference_audio=[args.ref_audio],
            reference_text=[ref_text],
            return_tensors="pt",
        )
        inputs = {k: (v.to("cpu") if hasattr(v, "to") else v) for k, v in inputs.items()}

        with torch.inference_mode():
            result = model.generate(
                **inputs,
                max_new_tokens=args.max_new_tokens,
                temperature=args.temperature,
                top_p=args.top_p,
                top_k=50,
                do_sample=True,
                return_dict_in_generate=True,
            )
            waveforms, lengths = model.decode_audio(result.codes)

        wav = waveforms[0, : int(lengths[0])].float().cpu().numpy()

        if len(wav) < sample_rate // 5:
            print(f"chunk {index}: only {len(wav) / sample_rate:.2f}s", file=sys.stderr)
            return 3

        print(f"chunk {index}: {len(wav) / sample_rate:.2f}s for {len(chunk)} chars", flush=True)
        pieces.append(wav)
        pieces.append(np.zeros(int(sample_rate * SILENCE_SECONDS), dtype=wav.dtype))

    final = np.concatenate(pieces[:-1])
    sf.write(args.out, final, sample_rate)
    print(f"OK {args.out} {len(final) / sample_rate:.2f}s in {len(chunks)} chunk(s)", flush=True)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
