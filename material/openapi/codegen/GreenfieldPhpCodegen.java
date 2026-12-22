package churchtools;

import io.swagger.v3.oas.models.OpenAPI;
import org.openapitools.codegen.languages.PhpClientCodegen;

import java.util.HashSet;
import java.util.Locale;
import java.util.Set;
import java.util.TreeSet;

public final class GreenfieldPhpCodegen extends PhpClientCodegen {
    @Override
    public void preprocessOpenAPI(OpenAPI api) {
        // The generator has already promoted inline models at this point.
        if (api.getComponents() != null && api.getComponents().getSchemas() != null) {
            Set<String> schemaNames = new TreeSet<>(api.getComponents().getSchemas().keySet());
            Set<String> used = new HashSet<>();
            used.add("modelinterface");
            for (String schema : schemaNames) {
                String base = super.toModelName(schema);
                if (!base.matches("[A-Za-z_][A-Za-z0-9_]*")) {
                    base = "Payload";
                }
                String name = base;
                int suffix = 2;
                // PHP class names and portable filenames share the same case-insensitive namespace.
                // Do not choose another raw schema key: PHP codegen maps some model names twice.
                while (used.contains(name.toLowerCase(Locale.ROOT))
                        || (!name.equals(schema) && schemaNames.contains(name))) {
                    name = base + suffix++;
                }
                modelNameMapping().put(schema, name);
                used.add(name.toLowerCase(Locale.ROOT));
            }
        }
        super.preprocessOpenAPI(api);
    }
}
