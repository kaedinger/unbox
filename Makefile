##############################################################
# Unbox - build system: the .txz package that the .plg installs
##############################################################

PLUGIN   := unbox
PLG_FILE := unbox.plg
VERSION  := $(shell date +%Y.%m.%d)
PKG_DIR  := pkg
BUILD    := build/$(PLUGIN)-$(VERSION)

.PHONY: package clean update-plg update-plg-hash

package:
	@echo "→ Building $(PLUGIN)-$(VERSION)"
	@rm -rf $(BUILD) && mkdir -p $(BUILD)
	@rsync -a usr/ $(BUILD)/usr/
	@rsync -a install/ $(BUILD)/install/
	@chmod 755 $(BUILD)/usr/local/emhttp/plugins/$(PLUGIN)/scripts/*
	@mkdir -p $(PKG_DIR)
	@cd $(BUILD) && tar --create --xz --owner=0 --group=0 --numeric-owner \
	  --file=../../$(PKG_DIR)/$(PLUGIN)-$(VERSION)-x86_64-1.txz install/ usr/
	@echo "✓ Package: $(PKG_DIR)/$(PLUGIN)-$(VERSION)-x86_64-1.txz"
	@$(MAKE) --no-print-directory update-plg-hash VERSION=$(VERSION)

update-plg:
	@sed -i "s|<!ENTITY version.*|<!ENTITY version   \"$(VERSION)\">|" $(PLG_FILE)
	@echo "✓ Updated .plg version to $(VERSION)"

update-plg-hash:
	@HASH=$$(sha256sum $(PKG_DIR)/$(PLUGIN)-$(VERSION)-x86_64-1.txz | cut -d' ' -f1); \
	sed -i "s|<SHA256>.*</SHA256>|<SHA256>$$HASH</SHA256>|" $(PLG_FILE); \
	echo "✓ Updated .plg SHA256 to $$HASH"

clean:
	@rm -rf build/ pkg/
