import tailwindcss from "tailwindcss";
import autoprefixer from "autoprefixer";

const fillMissingSource = {
  postcssPlugin: "fill-missing-source",
  Once(root) {
    if (!root.source?.input) return;
    root.walkDecls((decl) => {
      if (!decl.source?.input?.file) {
        decl.source = root.source;
      }
    });
  },
};

/** @type {import('postcss-load-config').Config} */
export default {
  plugins: [tailwindcss(), autoprefixer(), fillMissingSource],
};
