package churchtools;

import io.swagger.v3.core.util.Json;
import io.swagger.v3.oas.models.OpenAPI;
import io.swagger.v3.oas.models.media.Schema;
import org.openapitools.codegen.languages.PhpClientCodegen;
import org.openapitools.codegen.utils.ModelUtils;

import java.io.File;
import java.io.IOException;
import java.io.UncheckedIOException;
import java.util.HashSet;
import java.util.Locale;
import java.util.Set;
import java.util.TreeMap;
import java.util.TreeSet;

public final class GreenfieldPhpCodegen extends PhpClientCodegen {
    @Override
    public void preprocessOpenAPI(OpenAPI api) {
        // Reserve names even when their original schema is absent from this snapshot.
        Set<String> used = new HashSet<>();
        used.add("modelinterface");
        modelNameMapping().forEach((schema, name) -> {
            if (!name.matches("[A-Za-z_][A-Za-z0-9_]*") || !used.add(name.toLowerCase(Locale.ROOT))) {
                throw new IllegalArgumentException("Invalid or colliding locked PHP model name for " + schema);
            }
        });
        // The generator has already promoted inline models at this point.
        if (api.getComponents() != null && api.getComponents().getSchemas() != null) {
            Set<String> schemaNames = new TreeSet<>(api.getComponents().getSchemas().keySet());
            for (String schema : schemaNames) {
                if (modelNameMapping().containsKey(schema)) {
                    continue;
                }
                String base = super.toModelName(schema);
                if (!base.matches("[A-Za-z_][A-Za-z0-9_]*")) {
                    base = "Payload";
                }
                String name = base;
                int suffix = 2;
                while (used.contains(name.toLowerCase(Locale.ROOT))
                        || (!name.equals(schema) && schemaNames.contains(name))) {
                    name = base + suffix++;
                }
                modelNameMapping().put(schema, name);
                used.add(name.toLowerCase(Locale.ROOT));
            }
        }
        try {
            Json.mapper().writeValue(new File(System.getProperty("churchtools.modelNames")),
                    new TreeMap<>(modelNameMapping()));
        } catch (IOException error) {
            throw new UncheckedIOException("Cannot write the PHP model name registry", error);
        }
        super.preprocessOpenAPI(api);
    }

    @Override
    public String getTypeDeclaration(Schema schema) {
        if (schema != null && schema.get$ref() != null) {
            String name = modelNameMapping().get(ModelUtils.getSimpleRef(schema.get$ref()));
            if (name != null) {
                // A resolved model name is already a PHP identifier, not a second schema key.
                return "\\" + modelPackage() + "\\" + name;
            }
        }
        return super.getTypeDeclaration(schema);
    }
}
