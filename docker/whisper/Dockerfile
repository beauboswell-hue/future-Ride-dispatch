# Self-hosted speech-to-text for the console's Ask AI voice fallback
# (open-source Chromium, Brave, Firefox: browsers without a working Web Speech API).
#
# The upstream image is ~1.7 GB because it ships the whole build toolchain, so we
# copy only whisper-server and its ggml/whisper shared libraries into a slim
# runtime with ffmpeg. `--convert` makes whisper-server run ffmpeg on every upload
# (-ar 16000 -ac 1), so browser .webm/.ogg/.mp4 clips arrive as 16 kHz mono WAV.
#
# Internal only: no `ports:` in docker-compose.yml. The API reaches it at
# http://whisper:8080 on the compose network.

# Pinned upstream build (ghcr.io/ggml-org/whisper.cpp:main as of 2026-12-10, whisper 1.9.6).
FROM ghcr.io/ggml-org/whisper.cpp:main@sha256:3bfc7b757d5a20c7c956bd9ae460020a0a2d8b059f9b6194d495b65bf99a1ab9 AS upstream

# Same base OS as upstream, so the copied binaries match its glibc/libstdc++.
FROM ubuntu:22.04

ARG MODEL=ggml-base.en-q5_1.bin
ARG MODEL_SHA256=4baf70dd0d7c4247ba2b81fafd9c01005ac77c2f9ef064e00dcf195d0e2fdd2f

RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg libgomp1 curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

COPY --from=upstream /app/build/bin/whisper-server /usr/local/bin/whisper-server
COPY --from=upstream /app/build/bin/libwhisper.so* /app/build/bin/libggml*.so* /usr/local/lib/
RUN ldconfig

# Quantized English-only base model (~57 MB), checksum-verified.
RUN mkdir /models \
    && curl -fsSL -o /models/${MODEL} "https://huggingface.co/ggerganov/whisper.cpp/resolve/main/${MODEL}" \
    && echo "${MODEL_SHA256}  /models/${MODEL}" | sha256sum -c -

RUN useradd --system --no-create-home --shell /usr/sbin/nologin whisper
USER whisper
WORKDIR /tmp

ENV MODEL_PATH=/models/${MODEL}
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8080/health || exit 1

# -t 3 leaves one of the host's 4 cores for the API/DB during a transcription.
ENTRYPOINT ["sh", "-c", "exec whisper-server -m \"$MODEL_PATH\" --host 0.0.0.0 --port 8080 --convert --tmp-dir /tmp -l en -t ${WHISPER_THREADS:-3}"]
