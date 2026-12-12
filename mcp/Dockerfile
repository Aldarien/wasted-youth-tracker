# The python:3.12-slim tag floats (not pinned by digest); constraints.txt pins the
# Python packages. Regenerate it with pip freeze after changing dependencies.
FROM python:3.12-slim AS base
ENV PYTHONUNBUFFERED=1 PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1
WORKDIR /app
COPY pyproject.toml constraints.txt ./
COPY src ./src

FROM base AS test
RUN pip install -c constraints.txt ".[test]"
COPY tests ./tests
CMD ["python", "-m", "pytest", "-p", "no:cacheprovider"]

FROM base AS build
RUN pip install -c constraints.txt .

FROM python:3.12-slim
ENV PYTHONUNBUFFERED=1
COPY --from=build /usr/local/lib/python3.12/site-packages /usr/local/lib/python3.12/site-packages
RUN useradd --system --no-create-home --uid 10001 wyt
USER wyt
ENTRYPOINT ["python", "-m", "wyt_mcp"]
